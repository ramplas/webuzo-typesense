<?php
/*
 * Manages the Typesense service. It does not depend on Webuzo: it receives a progress
 * callback and only reaches the system through run(), http(), download(), link_release(),
 * current_version(), port_in_use() and pause(), which the tests replace.
 *
 * Compatible with PHP 7.4, the one in Webuzo 4.9.3 (EMPS 5.9): nothing exclusive to PHP 8.
 */

include_once(__DIR__.'/data.php');

class Typesense_Busy_Exception extends RuntimeException {}

class Typesense_Manager {
	use Typesense_Data;

	const MARKER = '# Managed by the Webuzo Typesense plugin';
	const RELEASES_API = 'https://api.github.com/repos/typesense/typesense/releases/latest';
	const DOWNLOADS = 'https://dl.typesense.org/releases';
	const PORT = 8108;
	const PEERING_PORT = 8107;

	// No collections:list, because it would reveal the names and schemas of other applications
	const KEY_ACTIONS = [
		'search' => ['documents:search'],
		'write' => ['documents:*', 'collections:create', 'collections:get', 'collections:update', 'collections:delete'],
	];
	const NEW_KEY_SECONDS = 600;
	const UNINSTALL_WORD = 'typesense';
	const MIN_WEBUZO = '4.9.3';

	const PANEL_KEY_NAME = 'Panel de Webuzo (interna)';
	const PANEL_ACTIONS = [
		'documents:search', 'collections:list', 'collections:get', 'synonym_sets:list', 'synonym_sets:get',
		'stats.json:list', 'metrics.json:list',
	];

	const MEMORY_ENV = 'TYPESENSE_MEMORY_USED_MAX_PERCENTAGE';
	const MIN_MEMORY_MB = 512;

	// SHA-256 of the units from earlier releases, marker included. Only these are replaced: any other was
	// edited by hand. When the template changes, add the hash of the one being replaced.
	const OLD_UNITS = [
		'cfd33fa285b2d28d45a12f677f2ca8a731e2946ffa3ee494c1f42adb8c4fac04', // 0.1.0
	];

	public $base = '/opt/typesense';
	public $data = '/var/lib/typesense';
	public $etc = '/etc/typesense';
	public $backups = '/var/backups/typesense';
	public $unit = '/etc/systemd/system/typesense-server.service';
	public $cron = '/etc/cron.d/webuzo-typesense';

	public $health_timeout = 7200;

	protected $progress;
	protected $operation = null;
	private $lock = null;
	private $gone = false;

	public function __construct($progress = null, array $paths = []){
		$this->progress = $progress;
		foreach($paths as $name => $path){
			$this->$name = $path;
		}
	}

	public function install(){
		return $this->operate('install', function(){
			$this->require_webuzo(!$this->is_installed());

			if($this->is_installed()){
				$this->step(typesense_t('Existing installation found: keeping its version and data'), 40);
				$this->write_cron();
				$this->run(['systemctl', 'daemon-reload']);
				$this->run(['systemctl', 'enable', 'typesense-server']);
				$this->start_with_current_unit();
				return typesense_t('Typesense %s reactivated', $this->current_version());
			}

			if(!$this->is_managed() && ($this->run(['systemctl', 'cat', 'typesense-server'], false) === 0 || is_file($this->etc.'/typesense-server.ini'))){
				throw new RuntimeException(typesense_t('There is already a typesense service that this plugin did not create. It was not changed.'));
			}
			if(!$this->is_managed() && $this->dir_has_files($this->data)){
				throw new RuntimeException(typesense_t('%s already contains data that this plugin did not create. It was not changed.', $this->data));
			}
			foreach([self::PORT, self::PEERING_PORT] as $port){
				if($this->port_in_use($port)){
					throw new RuntimeException(typesense_t('Port %s is already in use.', $port));
				}
			}

			$this->step(typesense_t('Creating the user and folders'), 10);
			if($this->run(['id', '-u', 'typesense'], false) !== 0){
				$this->run(['useradd', '--system', '--user-group', '--no-create-home', '--home-dir', $this->data, '--shell', '/sbin/nologin', 'typesense']);
			}
			$this->ensure_dir($this->data, 0700);
			$this->run(['chown', 'typesense:typesense', $this->data]);
			$this->ensure_dir($this->etc, 0700);
			$this->ensure_dir($this->backups, 0700);

			$this->step(typesense_t('Looking for the latest stable version'), 20);
			$release = $this->latest_release();
			$this->fetch_release($release);

			$this->step(typesense_t('Configuring the service'), 75);
			$this->write_env();
			$this->link_release($release);
			$this->write_file($this->unit, $this->unit_content(), 0644);
			$this->write_cron();
			$this->run(['systemctl', 'daemon-reload']);
			$this->run(['systemctl', 'enable', 'typesense-server']);

			$this->step(typesense_t('Starting up Typesense'), 90);
			$this->start_service();

			return typesense_t('Typesense %s installed', $release);
		});
	}

	public function upgrade(){
		return $this->operate('upgrade', function(){
			$this->require_webuzo();

			$this->require_installed();
			$from = $this->current_version();

			if(!$this->healthy()){
				throw new RuntimeException(typesense_t('Typesense is not responding. It must be running before you update.'));
			}

			$this->step(typesense_t('Looking for the latest stable version'), 5);
			$to = $this->latest_release();

			if(version_compare($to, $from, '<=')){
				return typesense_t('You already have the latest version (%s)', $from);
			}
			$this->fetch_release($to);

			$backup = $this->cold_backup('pre-upgrade', 2);

			try{
				$this->step(typesense_t('Switching from %s to %s', $from, $to), 60);
				$this->link_release($to);
				$this->step(typesense_t('Loading the index into memory with version %s', $to), 75);
				$this->start_service();
				$this->require_running_version($to);
			}catch(Throwable $e){
				$this->step(typesense_t('The update failed; restoring %s', $from), 85);
				try{
					$this->restore_files($backup, 'failed-upgrade');
					$this->start_service();
				}catch(Throwable $r){
					throw new RuntimeException(typesense_t('The update failed (%s) and so did the restore (%s). The untouched backup is in %s/%s', $e->getMessage(), $r->getMessage(), $this->backups, $backup));
				}
				throw new RuntimeException(typesense_t('The update failed and version %s was restored. Reason: %s', $from, $e->getMessage()));
			}

			return typesense_t('Updated from %s to %s', $from, $to);
		});
	}

	public function backup(){
		return $this->operate('backup', function(){
			$this->require_installed();
			$was_active = $this->active();
			$id = $this->cold_backup('manual', 1);
			if($was_active){
				$this->start_service();
			}
			return typesense_t('Backup created: %s', $id);
		});
	}

	public function restore($id){
		return $this->operate('restore', function() use ($id){
			$this->require_installed();
			$meta = $this->backup_meta($id);
			if($meta['label'] === 'failed-upgrade'){
				throw new RuntimeException(typesense_t('That backup comes from a failed update and cannot be restored.'));
			}
			$this->require_release($meta['version']);
			$this->require_space($this->backups.'/'.$id.'/data', 1);

			$previous = $this->current_version();
			$this->step(typesense_t('Restoring %s', $id), 40);
			$aside = null;

			try{
				$aside = $this->restore_files($id, 'pre-restore');
				$this->start_service();
			}catch(Throwable $e){
				if($aside === null){
					if(!is_dir($this->data)){
						throw new RuntimeException(typesense_t('The restore was interrupted (%s). The previous data is in %s', $e->getMessage(), $this->backups));
					}
					$this->start_service();
					throw $e;
				}
				$this->restore_files($aside, 'failed-restore');
				$this->start_service();
				throw new RuntimeException(typesense_t('The backup did not start, so the previous state (%s) was recovered. Reason: %s', $previous, $e->getMessage()));
			}
			return typesense_t('Backup %s restored (version %s)', $id, $meta['version']);
		});
	}

	public function delete_backup($id){
		return $this->operate('delete', function() use ($id){
			$this->backup_meta($id);
			$this->step(typesense_t('Deleting backup %s', $id), 30);
			$trash = $this->backups.'/.deleting-'.$id;
			$this->run(['mv', $this->backups.'/'.$id, $trash]);
			$this->run(['rm', '-rf', $trash]);
			return typesense_t('Backup %s deleted', $id);
		});
	}

	public static function key_spec(array $input){
		foreach(['description', 'collections', 'access', 'days'] as $name){
			if(!isset($input[$name]) || !is_string($input[$name])){
				throw new InvalidArgumentException(typesense_t('Some key details are missing.'));
			}
		}
		$description = trim($input['description']);
		if(!preg_match('/^[^\p{C}]{1,80}$/Du', $description)){
			throw new InvalidArgumentException(typesense_t('Enter a name of up to 80 characters.'));
		}
		if(!isset(self::KEY_ACTIONS[$input['access']])){
			throw new InvalidArgumentException(typesense_t('Choose a permission.'));
		}
		if(!in_array($input['days'], ['0', '30', '90', '365'], true)){
			throw new InvalidArgumentException(typesense_t('Choose an expiration from the list.'));
		}

		$collections = [];
		foreach(array_filter(array_map('trim', explode(',', $input['collections'])), 'strlen') as $name){
			// Typesense treats them as regular expressions: only a trailing * is allowed
			if($name !== '*' && !preg_match('/^[A-Za-z0-9_-]+\*?$/D', $name)){
				throw new InvalidArgumentException(typesense_t('“%s” is not valid. Use letters, numbers, hyphens, underscores and, at the end, a *.', $name));
			}
			$collections[] = $name === '*' ? '*' : preg_replace('/\*$/', '.*', $name);
		}
		if(!$collections || count($collections) > 50){
			throw new InvalidArgumentException(typesense_t('Enter between 1 and 50 collections.'));
		}

		$spec = [
			'description' => $description,
			'actions' => self::KEY_ACTIONS[$input['access']],
			'collections' => array_values(array_unique($collections)),
		];
		if($input['days'] !== '0'){
			$spec['expires_at'] = time() + 86400 * (int) $input['days'];
		}
		return $spec;
	}

	public function create_key(array $input){
		return $this->operate('create-key', function() use ($input){
			$this->require_installed();
			$spec = self::key_spec($input);
			$res = $this->api('POST', '/keys', $spec);
			if($res['code'] !== 201 || empty($res['json']['value']) || !isset($res['json']['id'])){
				throw new RuntimeException(typesense_t('Typesense did not create the key (HTTP %s).', $res['code']));
			}
			$id = (int) $res['json']['id'];

			// Typesense only shows the key when creating it. It stays for a few minutes in a file that
			// only root and the panel can read; it never goes through messages, tasks or arguments.
			try{
				$this->forget_new_key();
				$path = $this->base.'/panel/new-key-'.$id.'.json';
				$this->write_file($path, json_encode([
					'value' => $res['json']['value'], 'description' => $spec['description'],
					'access' => $input['access'], 'collections' => $spec['collections'],
				]), 0640);
				$this->save_state(['new_key' => ['id' => $id, 'at' => time()]]);
			}catch(Throwable $e){
				$this->api('DELETE', '/keys/'.$id);
				throw $e;
			}
			$this->run(['systemd-run', '--quiet', '--on-active='.self::NEW_KEY_SECONDS, 'rm', '-f', $path], false);
			return typesense_t('Key “%s” created', $spec['description']);
		});
	}

	public function delete_key($id){
		return $this->operate('delete-key', function() use ($id){
			$this->require_installed();
			if(!is_string($id) || !preg_match('/^\d{1,9}$/D', $id)){
				throw new InvalidArgumentException(typesense_t('Invalid key.'));
			}
			$res = $this->api('DELETE', '/keys/'.$id);
			if($res['code'] === 404){
				throw new RuntimeException(typesense_t('That key no longer exists.'));
			}
			if($res['code'] !== 200){
				throw new RuntimeException(typesense_t('Typesense did not revoke the key (HTTP %s).', $res['code']));
			}
			$state = $this->state();
			if(isset($state['new_key']['id']) && (int) $state['new_key']['id'] === (int) $id){
				$this->forget_new_key();
			}
			return typesense_t('Key revoked');
		});
	}

	public function forget_key(){
		return $this->operate('forget-key', function(){
			$this->forget_new_key();
			return typesense_t('The new key is no longer shown in the panel');
		});
	}

	private function forget_new_key(){
		foreach((array) glob($this->base.'/panel/new-key-*.json') as $path){
			$this->remove_file($path);
		}
		$this->save_state(['new_key' => null]);
	}

	public function new_key(array $state){
		if(empty($state['new_key']) || time() - $state['new_key']['at'] >= self::NEW_KEY_SECONDS){
			return null;
		}
		$raw = @file_get_contents($this->base.'/panel/new-key-'.(int) $state['new_key']['id'].'.json');
		$key = $raw === false ? null : json_decode($raw, true);
		return is_array($key) ? $key + ['seconds' => self::NEW_KEY_SECONDS - (time() - $state['new_key']['at'])] : null;
	}

	private function list_keys(){
		$res = $this->api('GET', '/keys');
		if($res['code'] !== 200 || !isset($res['json']['keys'])){
			throw new RuntimeException(typesense_t('Could not read the keys.'));
		}
		return array_map(function($key){
			return [
				'id' => (int) $key['id'],
				'prefix' => substr((string) $key['value_prefix'], 0, 4),
				'description' => (string) $key['description'],
				'actions' => $key['actions'],
				'collections' => $key['collections'],
				'expires_at' => $key['expires_at'] > 32503680000 ? 0 : (int) $key['expires_at'],
			];
		}, $this->ensure_panel_key($res['json']['keys']));
	}

	private function list_collections(){
		$res = $this->api('GET', '/collections?exclude_fields=fields');
		return $res['code'] === 200 ? array_slice(array_column((array) $res['json'], 'name'), 0, 200) : [];
	}

	public function service($action){
		if(!in_array($action, ['start', 'stop', 'restart'], true)){
			throw new InvalidArgumentException(typesense_t('Invalid action.'));
		}
		return $this->operate($action, function() use ($action){
			$this->require_installed();
			if($action !== 'stop'){
				$this->require_webuzo();
			}
			$this->step(typesense_t('Running %s', $action), 30);
			if($action !== 'start'){
				$this->stop_service();
			}
			if($action !== 'stop'){
				$this->start_with_current_unit();
			}
			return $action === 'stop' ? typesense_t('Service stopped') : typesense_t('Service running');
		});
	}

	public function check(){
		return $this->operate('check', function(){
			$this->require_installed();
			$state = $this->state();
			if(!empty($state['new_key']) && $this->new_key($state) === null){
				$this->forget_new_key();
			}
			$release = $this->latest_release();
			$current = $this->current_version();
			return version_compare($release, $current, '>')
				? typesense_t('A new version is available: %s', $release)
				: typesense_t('You already have the latest version (%s)', $current);
		});
	}

	public function deactivate(){
		if(!$this->is_managed() && !is_dir($this->base)){
			$this->remove_file($this->cron);
			return typesense_t('Typesense was already uninstalled');
		}
		return $this->operate('deactivate', function(){
			if($this->is_managed()){
				$this->run(['systemctl', 'disable', '--now', 'typesense-server']);
			}
			$this->remove_file($this->cron);
			return typesense_t('Service stopped. Your data is kept in %s', $this->data);
		});
	}

	public function uninstall($confirm){
		if($confirm !== self::UNINSTALL_WORD){
			throw new InvalidArgumentException(typesense_t('Type “%s” to confirm.', self::UNINSTALL_WORD));
		}
		// Without the marker, the folders could belong to another installation. Checked before operate(), which creates its own.
		if(!$this->is_managed()){
			throw new RuntimeException(typesense_t('Typesense was not installed by this plugin.'));
		}
		return $this->operate('uninstall', function(){
			foreach([$this->data, $this->backups, $this->etc, $this->base] as $dir){
				if(is_link($dir)){ // rm would delete the link and leave the data
					throw new RuntimeException(typesense_t('%s is a symbolic link. Nothing was deleted.', $dir));
				}
			}

			$this->step(typesense_t('Stopping the service'), 10);
			$this->run(['systemctl', 'disable', '--now', 'typesense-server']);
			$this->remove_file($this->cron);

			$this->step(typesense_t('Deleting data, backups and keys'), 40);
			foreach([$this->data, $this->data.'.incoming', $this->backups, $this->etc, $this->base.'/releases'] as $dir){
				$this->run(['rm', '-rf', $dir]);
			}

			// The marker is removed last, so this can be retried if something fails before
			$this->step(typesense_t('Deleting the service'), 80);
			$this->remove_user();
			$this->remove_file($this->unit);
			$this->remove_file($this->memory_conf());
			@rmdir(dirname($this->memory_conf()));
			$this->run(['systemctl', 'daemon-reload'], false);
			$this->run(['systemctl', 'reset-failed', 'typesense-server'], false);
			$this->run(['rm', '-rf', $this->base]);
			$this->gone = true;
			return typesense_t('Typesense and all its data were deleted');
		});
	}

	public static function memory_spec(array $input){
		$guard = isset($input['guard']) ? $input['guard'] : '';
		$limit = isset($input['limit']) ? $input['limit'] : '';
		if(!in_array($guard, ['', '0', '1'], true) || !is_string($limit)){
			throw new InvalidArgumentException(typesense_t('Some memory settings are not valid.'));
		}
		$limit = str_replace(',', '.', trim($limit));
		if($limit !== '' && (!preg_match('/^\d{1,5}(?:\.\d)?$/D', $limit) || $limit * 1024 < self::MIN_MEMORY_MB)){
			throw new InvalidArgumentException(typesense_t('Enter the maximum in GB, from 0.5 and with one decimal at most, or leave it empty.'));
		}
		return ['guard' => $guard === '1', 'limit_mb' => $limit === '' ? 0 : (int) round($limit * 1024)];
	}

	public function memory(array $input){
		return $this->operate('memory', function() use ($input){
			$this->require_installed();
			$spec = self::memory_spec($input);
			$now = $this->memory_settings();
			if($spec['guard'] === $now['guard'] && $spec['limit_mb'] === $now['limit_mb']){
				return typesense_t('There were no changes to the memory limits');
			}
			if($spec['limit_mb'] && $spec['limit_mb'] !== $now['limit_mb']){
				$this->require_memory($spec['limit_mb']);
			}

			$env = (string) file_get_contents($this->etc.'/env');
			$conf = is_file($this->memory_conf()) ? (string) file_get_contents($this->memory_conf()) : '';
			$new_env = $env;
			if($spec['guard'] !== $now['guard']){
				$new_env = preg_replace('/^'.self::MEMORY_ENV.'=.*(?:\n|\z)/m', '', $env);
				if($spec['guard']){
					$new_env = rtrim($new_env, "\n")."\n".self::MEMORY_ENV.'='.$this->memory_percentage()."\n";
				}
			}

			// Without the start limit, an index that does not fit would be loaded again and again
			$new_conf = $spec['limit_mb'] ? self::MARKER."\n[Unit]\nStartLimitIntervalSec=3600\nStartLimitBurst=5\n\n[Service]\nMemoryMax=".$spec['limit_mb']."M\n" : '';
			$was_active = $this->active();
			$this->step(typesense_t('Applying the memory limits'), 40);
			try{
				$this->apply_memory($new_env, $new_conf, $was_active);
			}catch(Throwable $e){
				try{
					$this->apply_memory($env, $conf, $was_active);
				}catch(Throwable $r){
					throw new RuntimeException(typesense_t('The memory limits failed (%s) and Typesense did not start with the previous ones either (%s).', $e->getMessage(), $r->getMessage()));
				}
				throw new RuntimeException(typesense_t('The previous memory limits were restored. Reason: %s', $e->getMessage()));
			}
			return typesense_t('Memory limits saved');
		});
	}

	private function apply_memory($env, $conf, $start){
		if($start){
			$this->stop_service();
		}
		$this->write_file($this->etc.'/env', $env, 0600);
		if($conf === ''){
			$this->remove_file($this->memory_conf());
		}else{
			$this->ensure_dir(dirname($this->memory_conf()), 0755);
			$this->write_file($this->memory_conf(), $conf, 0644);
		}
		$this->run(['systemctl', 'daemon-reload']);
		if($start){
			$this->start_service();
		}
	}

	private function require_memory($limit){
		$total = $this->memory_total();
		if($total && $limit > $total - 512){
			throw new RuntimeException(typesense_t('The server has %s GB of RAM. Leave at least 0.5 GB for the rest.', round($total / 1024, 1)));
		}
		try{
			$used = (float) $this->send('GET', '/metrics.json')['typesense_memory_resident_bytes'] / 1048576;
		}catch(Throwable $e){
			return; // Stopped or loading: if it does not fit, it will not start and the change is undone
		}
		if($limit < $used * 1.25){
			throw new RuntimeException(typesense_t('Typesense already uses %s GB. Set at least %s GB so it can start and grow.', round($used / 1024, 1), ceil($used * 1.25 / 102.4) / 10));
		}
	}

	private function memory_conf(){
		return $this->unit.'.d/memory.conf';
	}

	private function memory_settings(){
		$percentage = preg_match('/^'.self::MEMORY_ENV.'=(\d+)\s*$/m', (string) @file_get_contents($this->etc.'/env'), $m) ? (int) $m[1] : 100;
		$limit = preg_match('/^MemoryMax=(\d+)M$/m', (string) @file_get_contents($this->memory_conf()), $m) ? (int) $m[1] : 0;
		$total = $this->memory_total();
		$guard = $percentage < 100;
		return [
			'guard' => $guard, 'limit_mb' => $limit, 'total_mb' => $total,
			'reserve_mb' => $total ? (int) min(500, (100 - ($guard ? $percentage : $this->memory_percentage())) * $total / 100) : 500,
		];
	}

	// Typesense never reserves more than 500 MB, whatever the percentage: this is the one that gets closest
	private function memory_percentage(){
		$total = $this->memory_total();
		return $total ? (int) max(50, min(99, floor(100 - 50000 / $total))) : 90;
	}

	protected function memory_total(){
		return preg_match('/^MemTotal:\s+(\d+) kB/m', (string) @file_get_contents('/proc/meminfo'), $m) ? (int) ($m[1] / 1024) : 0;
	}

	// Looks at how the last run ended: a normal stop after the failure clears it
	private static function out_of_memory(array $logs){
		foreach(array_reverse($logs) as $line){
			if(preg_match('/ systemd\[\d+\]: .*(?:(oom-kill)|Deactivated successfully|: Succeeded\.)/', $line, $m)){
				return isset($m[1]) && $m[1] !== '';
			}
		}
		return false;
	}

	private function remove_user(){
		$out = [];
		$this->run(['getent', 'passwd', 'typesense'], false, $out);
		$end = ':'.$this->data.':/sbin/nologin';
		if(isset($out[0]) && substr($out[0], -strlen($end)) === $end){
			$this->run(['userdel', 'typesense'], false);
		}
	}

	public function state(){
		$raw = @file_get_contents($this->base.'/panel/state.json');
		$state = $raw === false ? null : json_decode($raw, true);
		return is_array($state) ? $state : [];
	}

	protected function save_state(array $changes, $inspect = false){
		$state = array_merge($this->state(), $changes);
		if($inspect){
			$installed = $this->is_installed();
			$logs = [];
			if($installed){
				$this->run(['journalctl', '-u', 'typesense-server', '-n', '200', '--no-pager', '-o', 'short-iso'], false, $logs);
			}
			$state = array_merge($state, [
				'installed' => $installed,
				'version' => $installed ? $this->current_version() : null,
				'active' => $installed && $this->active(),
				'healthy' => $installed && $this->healthy(),
				'backups' => $this->list_backups(),
				'logs' => $logs,
				'updated_at' => time(),
			]);
			$state['memory'] = $installed ? $this->memory_settings() : null;
			$state['rejecting'] = $state['healthy'] && $this->rejecting();
			$state['oom'] = $installed && !$state['healthy'] && self::out_of_memory($logs);
			if($state['healthy']){
				try{
					$state['keys'] = $this->list_keys();
					$state['collections'] = $this->list_collections();
				}catch(Throwable $e){
				}
			}
		}

		$dir = $this->base.'/panel';
		$this->ensure_dir($this->base, 0755);
		$this->ensure_dir($dir, 0750);
		$json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		$this->write_file($dir.'/state.json', $json, 0640);
		$this->run(['chgrp', '-R', 'webuzo', $dir], false);
	}

	private function operate($name, $callback){
		$this->ensure_dir($this->base, 0755);
		$this->lock = fopen($this->base.'/lock', 'c');
		if(!$this->lock || !flock($this->lock, LOCK_EX | LOCK_NB)){
			if($this->lock){
				fclose($this->lock);
				$this->lock = null;
			}
			throw new Typesense_Busy_Exception(typesense_t('Another Typesense operation is in progress.'));
		}
		chmod($this->base.'/lock', 0600);
		$this->operation = $name;
		$this->gone = false;

		try{
			$this->step(typesense_t('Getting started'), 1);
			$message = $callback();
			$this->finish('ok', $message);
			return $message;
		}catch(Throwable $e){
			$this->finish('error', $e->getMessage());
			throw $e;
		}finally{
			flock($this->lock, LOCK_UN);
			fclose($this->lock);
			$this->lock = null;
		}
	}

	private function finish($status, $message){
		if($this->gone){
			return;
		}
		$this->save_state(['operation' => [
			'name' => $this->operation, 'status' => $status, 'message' => $message, 'parts' => typesense_message_parts($message), 'at' => time(),
		]], true);
	}

	protected function step($message, $percent){
		$this->save_state(['operation' => [
			'name' => $this->operation, 'status' => 'running', 'message' => $message, 'parts' => typesense_message_parts($message), 'percent' => $percent, 'at' => time(),
		]]);
		if($this->progress){
			call_user_func($this->progress, $message, $percent);
		}
	}

	protected function latest_release(){
		$res = $this->http('GET', self::RELEASES_API, ['Accept: application/vnd.github+json'], 30);
		$json = json_decode($res['body'], true);
		if($res['code'] !== 200 || !is_array($json) || empty($json['tag_name'])){
			throw new RuntimeException(typesense_t('GitHub did not return the latest version (HTTP %s).', $res['code']));
		}
		if(!preg_match('/^v(\d+\.\d+(?:\.\d+)?)$/', $json['tag_name'], $m)){
			throw new RuntimeException(typesense_t('Unexpected version tag: %s', $json['tag_name']));
		}

		$this->save_state(['latest' => $m[1], 'checked_at' => time()]);
		return $m[1];
	}

	protected function arch(){
		$machine = php_uname('m');
		$map = ['x86_64' => 'amd64', 'amd64' => 'amd64', 'aarch64' => 'arm64', 'arm64' => 'arm64'];
		if(!isset($map[strtolower($machine)])){
			throw new RuntimeException(typesense_t('Unsupported architecture: %s', $machine));
		}
		return $map[strtolower($machine)];
	}

	private function fetch_release($version){
		$dir = $this->base.'/releases/'.$version;
		$this->ensure_dir($this->base.'/releases', 0755);

		if(!is_file($dir.'/typesense-server')){
			$this->download_release($version, $dir);
		}

		// Without configuration it prints "Typesense X" and exits with an error: enough to know that it
		// works on this system before stopping anything.
		$this->step(typesense_t('Checking the binary'), 50);
		$out = [];
		$this->run(['runuser', '-u', 'typesense', '--', 'env', '-i', $dir.'/typesense-server'], false, $out);
		if(!in_array('Typesense '.$version, array_map('trim', $out), true)){
			throw new RuntimeException(typesense_t('The binary does not work on this server: %s', implode(' ', array_slice($out, 0, 5))));
		}
	}

	private function download_release($version, $dir){
		$free = disk_free_space($this->base);
		if($free !== false && $free < 1024 * 1048576){
			throw new RuntimeException(typesense_t('The download needs 1 GB free in %s.', $this->base));
		}

		$partial = $this->base.'/releases/.partial';
		$this->run(['rm', '-rf', $partial]);
		$this->ensure_dir($partial, 0755);

		try{
			$this->step(typesense_t('Downloading Typesense %s', $version), 30);
			$file = $partial.'/release.tar.gz';
			$this->download(self::DOWNLOADS.'/'.$version.'/typesense-server-'.$version.'-linux-'.$this->arch().'.tar.gz', $file);
			$this->run(['tar', '-xzf', $file, '-C', $partial, '--no-same-owner', '--no-same-permissions', '--', 'typesense-server', 'typesense-server.md5.txt']);
			$this->remove_file($file);

			// Typesense does not publish a SHA-256. This MD5 comes in the same archive: it detects
			// damaged downloads, but authenticity depends on HTTPS.
			$binary = $partial.'/typesense-server';
			$md5 = strtolower(substr(trim((string) @file_get_contents($binary.'.md5.txt')), 0, 32));
			if(is_link($binary) || !is_file($binary) || !hash_equals($md5, (string) md5_file($binary))){
				throw new RuntimeException(typesense_t('The download is damaged: the MD5 does not match.'));
			}
			chmod($binary, 0755);
			$this->run(['rm', '-rf', $dir]);
			$this->run(['mv', $partial, $dir]);
		}catch(Throwable $e){
			$this->run(['rm', '-rf', $partial], false);
			throw $e;
		}
	}

	private function require_release($version){
		if(!preg_match('/^\d+\.\d+(?:\.\d+)?$/', $version) || !is_file($this->base.'/releases/'.$version.'/typesense-server')){
			throw new RuntimeException(typesense_t('The binary for version %s is missing.', $version));
		}
	}

	private function cold_backup($label, $copies){
		$this->require_space($this->data, $copies);
		$version = $this->current_version();
		$id = $this->new_backup_id($version, $label);
		$partial = $this->backups.'/.partial-'.$id;
		$was_active = $this->active();

		$this->step(typesense_t('Stopping the service and copying the data'), 55);
		try{
			$this->stop_service();
			$this->ensure_dir($partial, 0700);
			$this->run(['cp', '-a', $this->data, $partial.'/data']);
			$this->write_meta($partial, $version, $label);
			$this->run(['mv', $partial, $this->backups.'/'.$id]);
		}catch(Throwable $e){
			$this->run(['rm', '-rf', $partial], false);
			if($was_active){
				$this->start_service();
			}
			throw $e;
		}
		return $id;
	}

	private function restore_files($id, $aside_label){
		$meta = $this->backup_meta($id);
		$this->require_release($meta['version']);
		$this->stop_service();

		$incoming = $this->data.'.incoming';
		$this->run(['rm', '-rf', $incoming]);
		$this->run(['cp', '-a', $this->backups.'/'.$id.'/data', $incoming]);

		$version = $this->current_version();
		$aside = $this->new_backup_id($version, $aside_label);
		$this->ensure_dir($this->backups.'/'.$aside, 0700);
		$this->run(['mv', $this->data, $this->backups.'/'.$aside.'/data']);
		$this->run(['mv', $incoming, $this->data]);
		$this->write_meta($this->backups.'/'.$aside, $version, $aside_label);
		$this->link_release($meta['version']);
		return $aside;
	}

	private function new_backup_id($version, $label){
		return gmdate('Ymd-His').'-'.bin2hex(random_bytes(2)).'-'.$version.'-'.$label;
	}

	private function write_meta($dir, $version, $label){
		$this->write_file($dir.'/meta.json', json_encode(['version' => $version, 'label' => $label, 'created_at' => time()]), 0600);
	}

	private function backup_meta($id){
		if(!self::valid_backup_id($id)){
			throw new InvalidArgumentException(typesense_t('Invalid backup identifier.'));
		}
		$raw = @file_get_contents($this->backups.'/'.$id.'/meta.json');
		$meta = $raw === false ? null : json_decode($raw, true);
		if(!is_array($meta) || !isset($meta['version'], $meta['label']) || !is_dir($this->backups.'/'.$id.'/data')){
			throw new RuntimeException(typesense_t('The backup does not exist or is incomplete.'));
		}
		return $meta;
	}

	public static function valid_backup_id($id){
		return is_string($id) && preg_match('/^\d{8}-\d{6}-[0-9a-f]{4}-\d+\.\d+(?:\.\d+)?-[a-z-]+$/D', $id) === 1;
	}

	private function list_backups(){
		$list = [];
		foreach((array) @scandir($this->backups) as $id){
			if(!self::valid_backup_id($id)){
				continue;
			}
			try{
				$list[] = ['id' => $id] + $this->backup_meta($id);
			}catch(Throwable $e){
				continue;
			}
		}
		return array_reverse($list);
	}

	private function require_space($source, $copies){
		$out = [];
		$this->run(['du', '-sk', $source], true, $out);
		$needed = ((int) $out[0]) * 1024 * $copies + 100 * 1048576;
		foreach([$this->backups, dirname($this->data)] as $dir){
			$free = disk_free_space($dir);
			if($free !== false && $free < $needed){
				throw new RuntimeException(typesense_t('Not enough space in %s: %s MB free are needed.', $dir, ceil($needed / 1048576)));
			}
		}
	}

	private function unit_content(){
		$template = file_get_contents(dirname(__DIR__).'/templates/typesense-server.service');
		if($template === false){
			throw new RuntimeException(typesense_t('Could not read the service template.'));
		}
		return self::MARKER."\n".$template;
	}

	// Brings the unit of earlier releases up to date. If it is already running, it waits for the next restart.
	private function start_with_current_unit(){
		$old = (string) file_get_contents($this->unit);
		if(!in_array(hash('sha256', $old), self::OLD_UNITS, true) || $this->active()){
			$this->start_service();
			return;
		}
		$new = $this->unit_content();
		try{
			$this->write_file($this->unit, $new, 0644);
			$this->run(['systemctl', 'daemon-reload']);
			$this->start_service();
		}catch(Throwable $e){
			try{
				$this->run(['systemctl', 'stop', 'typesense-server'], false);
				$this->write_file($this->unit, $old, 0644);
				$this->run(['systemctl', 'daemon-reload']);
				$this->start_service();
			}catch(Throwable $r){
				throw new RuntimeException(typesense_t('The new service configuration failed (%s) and Typesense did not start with the previous one either (%s).', $e->getMessage(), $r->getMessage()));
			}
			throw new RuntimeException(typesense_t('Typesense is running with the previous service configuration, because the new one failed. Reason: %s', $e->getMessage()));
		}
	}

	private function start_service(){
		$this->run(['systemctl', 'reset-failed', 'typesense-server'], false);
		$this->run(['systemctl', 'start', 'typesense-server']);
		$restarts = $this->restart_count();
		$deadline = $this->health_timeout;
		while(!$this->healthy()){
			if($this->restart_count() - $restarts >= 3){
				$this->run(['systemctl', 'stop', 'typesense-server'], false);
				throw new RuntimeException(typesense_t('Typesense exits on startup. Check: journalctl -u typesense-server'));
			}
			if($deadline <= 0){
				throw new RuntimeException(typesense_t('Typesense did not respond within %s seconds. Check: journalctl -u typesense-server', $this->health_timeout));
			}
			$this->pause(2);
			$deadline -= 2;
		}
	}

	private function restart_count(){
		$out = [];
		$this->run(['systemctl', 'show', '-p', 'NRestarts', 'typesense-server'], false, $out);
		return preg_match('/^NRestarts=(\d+)$/m', implode("\n", $out), $m) ? (int) $m[1] : 0;
	}

	private function stop_service(){
		$this->run(['systemctl', 'stop', 'typesense-server']);
	}

	protected function active(){
		return $this->run(['systemctl', 'is-active', '--quiet', 'typesense-server'], false) === 0;
	}

	protected function healthy(){
		try{
			return $this->http('GET', $this->url('/health'), [], 3)['code'] === 200;
		}catch(Throwable $e){
			return false;
		}
	}

	// It also rejects new keys, the panel's included: without this, the reason would not show anywhere
	private function rejecting(){
		try{
			$health = json_decode($this->http('GET', $this->url('/health'), [], 3)['body'], true);
		}catch(Throwable $e){
			return false;
		}
		return isset($health['resource_error']) && $health['resource_error'] === 'OUT_OF_MEMORY';
	}

	private function require_running_version($version){
		$res = $this->api('GET', '/debug');
		if($res['code'] !== 200 || !isset($res['json']['version']) || $res['json']['version'] !== $version){
			throw new RuntimeException(typesense_t('The service is not running version %s.', $version));
		}
	}

	private function api($method, $path, $body = null, $timeout = 10, $key = null){
		$headers = ['X-TYPESENSE-API-KEY: '.($key === null ? $this->api_key() : $key), 'Content-Type: application/json'];
		$res = $this->http($method, $this->url($path), $headers, $timeout, $body === null || is_string($body) ? $body : json_encode($body));
		return ['code' => $res['code'], 'json' => json_decode($res['body'], true)];
	}

	private function url($path){
		return 'http://127.0.0.1:'.self::PORT.$path;
	}

	private function api_key(){
		$env = (string) @file_get_contents($this->etc.'/env');
		if(!preg_match('/^TYPESENSE_API_KEY=(\S+)$/m', $env, $m)){
			throw new RuntimeException(typesense_t('The admin key was not found in %s/env', $this->etc));
		}
		return $m[1];
	}

	private function write_env(){
		if(is_file($this->etc.'/env')){
			return;
		}
		$lines = [
			'TYPESENSE_API_KEY='.bin2hex(random_bytes(32)),
			'TYPESENSE_DATA_DIR='.$this->data,
			'TYPESENSE_API_ADDRESS=127.0.0.1',
			'TYPESENSE_API_PORT='.self::PORT,
			// Without this, the internal port would listen on the server IP
			'TYPESENSE_PEERING_ADDRESS=127.0.0.1',
			'TYPESENSE_PEERING_PORT='.self::PEERING_PORT,
			self::MEMORY_ENV.'='.$this->memory_percentage(),
		];
		$this->write_file($this->etc.'/env', implode("\n", $lines)."\n", 0600);
	}

	private function write_cron(){
		if(!is_dir(dirname($this->cron))){
			return;
		}
		$line = random_int(0, 59).' '.random_int(2, 5).' * * * root /usr/local/emps/bin/php /usr/local/webuzo/cli.php --typesense-check >/dev/null 2>&1';
		$this->write_file($this->cron, self::MARKER."\n".$line."\n", 0644);
	}

	private function is_managed(){
		return strpos((string) @file_get_contents($this->unit), self::MARKER) === 0;
	}

	private function is_installed(){
		return $this->is_managed() && $this->current_version() !== null && is_file($this->etc.'/env');
	}

	private function require_webuzo($strict = false){
		$version = $this->webuzo_version();
		if($version === null && $strict){
			throw new RuntimeException(typesense_t('Could not confirm that this server has Webuzo %s or later. Check it with: webuzo -v', self::MIN_WEBUZO));
		}
		if($version !== null && version_compare($version, self::MIN_WEBUZO, '<')){
			throw new RuntimeException(typesense_t('This plugin requires Webuzo %s or later, and this server has %s. Update Webuzo and try again.', self::MIN_WEBUZO, $version));
		}
	}

	// Webuzo does not document the output format: unless there is exactly one version, do not guess
	private function webuzo_version(){
		$out = [];
		$this->run(['timeout', '30', '/usr/local/emps/bin/php', '/usr/local/webuzo/cli.php', '--version'], false, $out);
		preg_match_all('/(?<![\d.])\d+\.\d+(?:\.\d+)*(?![\d.]*\d)/', implode("\n", $out), $m);
		$found = array_values(array_unique($m[0]));
		return count($found) === 1 ? $found[0] : null;
	}

	private function require_installed(){
		if(!$this->is_installed()){
			throw new RuntimeException(typesense_t('Typesense was not installed by this plugin.'));
		}
	}

	private function dir_has_files($dir){
		return is_dir($dir) && count((array) scandir($dir)) > 2;
	}

	private function ensure_dir($dir, $mode){
		if(!is_dir($dir) && !mkdir($dir, $mode, true)){
			throw new RuntimeException(typesense_t('Could not create %s', $dir));
		}
		chmod($dir, $mode);
	}

	// Atomic write; the content never exists with permissions wider than $mode
	private function write_file($path, $content, $mode){
		$tmp = $path.'.tmp';
		$this->remove_file($tmp);
		$old = umask(0077);
		$ok = file_put_contents($tmp, $content);
		umask($old);
		if($ok !== strlen($content) || !chmod($tmp, $mode) || !rename($tmp, $path)){
			throw new RuntimeException(typesense_t('Could not write %s', $path));
		}
	}

	private function remove_file($path){
		if(is_file($path) && !unlink($path)){
			throw new RuntimeException(typesense_t('Could not delete %s', $path));
		}
	}

	protected function run(array $args, $must_succeed = true, &$output = null){
		$output = [];
		exec(implode(' ', array_map('escapeshellarg', $args)).' 2>&1', $output, $rc);
		if($must_succeed && $rc !== 0){
			throw new RuntimeException(typesense_t('"%s" failed (%s): %s', $args[0], $rc, implode(' ', array_slice($output, -3))));
		}
		return $rc;
	}

	public function current_version(){
		$link = $this->base.'/current';
		return is_link($link) ? basename(readlink($link)) : null;
	}

	protected function link_release($version){
		$tmp = $this->base.'/current.new';
		if(is_link($tmp)){
			unlink($tmp);
		}
		if(!symlink($this->base.'/releases/'.$version, $tmp) || !rename($tmp, $this->base.'/current')){
			throw new RuntimeException(typesense_t('Could not activate version %s', $version));
		}
	}

	protected function port_in_use($port){
		$socket = @fsockopen('127.0.0.1', $port, $errno, $error, 2);
		if($socket){
			fclose($socket);
			return true;
		}
		return false;
	}

	protected function pause($seconds){
		sleep($seconds);
	}

	// The key stays inside the process: on the command line, any user could see it with ps
	protected function http($method, $url, array $headers, $timeout, $body = null){
		$ch = $this->curl($url, $timeout);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		if($body !== null){
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		}
		$response = curl_exec($ch);
		if($response === false){
			throw new RuntimeException(typesense_t('Connection error: %s', curl_error($ch)));
		}
		return ['code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $response];
	}

	protected function download($url, $path){
		$file = fopen($path, 'wb');
		if(!$file){
			throw new RuntimeException(typesense_t('Could not write %s', $path));
		}
		$ch = $this->curl($url, 1800);
		curl_setopt($ch, CURLOPT_FILE, $file);
		curl_setopt($ch, CURLOPT_FAILONERROR, true);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
		curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
		$ok = curl_exec($ch);
		$error = curl_error($ch);
		$closed = fclose($file);
		if(!$ok || !$closed){
			throw new RuntimeException(typesense_t('The download failed: %s', $error));
		}
	}

	private function curl($url, $timeout){
		if(!function_exists('curl_init')){
			throw new RuntimeException(typesense_t('Webuzo\'s PHP does not have the curl extension.'));
		}
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_USERAGENT, 'webuzo-typesense-plugin');
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(15, $timeout));
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
		if(strpos($url, 'http://127.0.0.1') === 0){
			curl_setopt($ch, CURLOPT_PROXY, '');
		}
		return $ch;
	}
}
