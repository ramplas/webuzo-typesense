<?php
// php tests/typesense.php — simula Linux, GitHub, Typesense y Webuzo. No toca el sistema.
error_reporting(E_ALL);
set_error_handler(function($n, $m, $f, $l){
	if(error_reporting() & $n){ throw new ErrorException($m, 0, $n, $f, $l); }
});

// ---- Webuzo simulado
$filters = []; $acts = []; $bg = []; $hooks = [];
function register_activation_hook($f, $c){ $GLOBALS['hooks']['on'] = $c; }
function register_deactivation_hook($f, $c){ $GLOBALS['hooks']['off'] = $c; }
function add_filter($n, $c, $p = 10, $a = 1){ $GLOBALS['filters'][$n] = $c; }
function admin_act($n, $c){ $GLOBALS['acts'][$n] = $c; }
function theme_for_act($f, $n){ $f(); }
function task_get_current(){ return 7; }
function task_create($n, $t){ return 7; }
function task_start($i){}
function task_update($i, $t, $p){ $GLOBALS['task'] = [$t, $p]; }
function root_bg_exec($c){ $GLOBALS['bg'][] = $c; }
function __($s){ return $s; }
$globals = ['ind' => 'index.php?', 'panel_url' => '', 'web_admin' => sys_get_temp_dir()];

require __DIR__.'/../typesense.php';
require __DIR__.'/fake_api.php';
typesense_lang('es'); // Las comprobaciones leen los textos en español; el inglés se comprueba al final

class Fake extends Typesense_Manager {
	public $cur, $on = false, $latest = '30.1', $fail = [], $crash = '', $restarts = 0, $calls = [], $port = false, $bad_hash = false;
	protected function arch(){ return 'amd64'; }
	protected function pause($s){}
	public $ram = 8192, $journal = [], $health = '{}';
	protected function memory_total(){ return $this->ram; }
	protected function port_in_use($p){ return $this->port === $p; }
	public function current_version(){ return $this->cur; }
	protected function link_release($v){ $this->cur = $v; }
	public $downloads = 0, $passwd = '', $webuzo = ['4.9.3'];
	protected function download($u, $p){ $this->downloads++; if(!preg_match('#^https://dl\.typesense\.org/releases/([\d.]+)/typesense-server-\1-linux-amd64\.tar\.gz$#', $u)){ throw new RuntimeException("url $u"); } file_put_contents($p, 'tar'); }
	public $api, $sent, $timeouts = [];
	protected function http($m, $u, array $h, $t, $b = null){
		if($u === self::RELEASES_API){
			$v = $this->latest;
			return ['code' => 200, 'body' => json_encode(['tag_name' => "v$v"])];
		}
		if(!$this->on){ throw new RuntimeException('conexión rechazada'); }
		if(strpos($u, '/health')){ return ['code' => 200, 'body' => $this->health]; }
		$this->api = $this->api ?: new Fake_Api;
		if(strpos($u, '/debug')){ return ['code' => 200, 'body' => json_encode(['state' => 1, 'version' => $this->cur])]; }
		if($m !== 'GET' && strpos((string) $b, 'Panel de') === false){ $this->sent = json_decode((string) $b, true); }
		$this->timeouts[] = $t;
		return $this->api->handle($m, $u, $b, substr($h[0], strlen('X-TYPESENSE-API-KEY: ')));
	}
	protected function run(array $a, $must = true, &$out = null){
		$out = []; $c = implode(' ', $a); $this->calls[] = $c;
		foreach($this->fail as $k => $f){
			if(strpos($c, $f) === 0){ unset($this->fail[$k]); if($must){ throw new RuntimeException("falló $f"); } return 1; }
		}
		switch($a[0]){
			case 'timeout': $out = $this->webuzo; return 0;
			case 'id': return 1;
			case 'journalctl': $out = $this->journal; return 0;
			case 'getent': $out = [$this->passwd ?: 'typesense:x:990:990::'.$this->data.':/sbin/nologin']; return 0;
			case 'du': $out = ["1\tx"]; return 0;
			case 'runuser': $out = ['Typesense '.basename(dirname($a[6])), 'Invalid configuration: x']; return 1;
			case 'tar':
				file_put_contents($a[4].'/typesense-server', 'bin'); file_put_contents($a[4].'/typesense-server.md5.txt', $this->bad_hash ? str_repeat('0', 32) : md5('bin'));
				return 0;
			case 'cp': self::copy($a[2], $a[3]); return 0;
			case 'mv': if(!rename($a[1], $a[2])){ throw new RuntimeException('mv'); } return 0;
			case 'rm': if($a[2] === $this->base && PHP_OS_FAMILY === 'Windows'){ $this->late = true; return 0; } self::wipe($a[2]); return 0;
			case 'systemctl':
				if($a[1] === 'is-active'){ return $this->on ? 0 : 3; }
				if($a[1] === 'stop' || $a[1] === 'disable'){ $this->on = false; }
				if($a[1] === 'cat'){ return is_file($this->unit) ? 0 : 1; }
				if($a[1] === 'show'){ $out = ['NRestarts='.($this->crash === $this->cur ? $this->restarts++ : 0)]; return 0; }
				if($a[1] === 'start' && $this->crash !== $this->cur){ $this->on = true; file_put_contents($this->data.'/db', $this->cur); }
		}
		return 0;
	}
	// Windows no borra el archivo de bloqueo mientras está abierto; Linux sí
	public $late = false;
	public function uninstall($c){ $r = parent::uninstall($c); if($this->late){ self::wipe($this->base); $this->late = false; } return $r; }
	static function copy($a, $b){ mkdir($b); foreach(array_diff(scandir($a), ['.', '..']) as $f){ is_dir("$a/$f") ? self::copy("$a/$f", "$b/$f") : copy("$a/$f", "$b/$f"); } }
	static function wipe($d){ if(!is_dir($d)){ return; } foreach(array_diff(scandir($d), ['.', '..']) as $f){ is_dir("$d/$f") ? self::wipe("$d/$f") : unlink("$d/$f"); } rmdir($d); }
}

$root = sys_get_temp_dir().'/typesense-test-'.bin2hex(random_bytes(4));
mkdir($root);
register_shutdown_function(function() use ($root){ Fake::wipe($root); });
$n = 0; $passed = 0;
function fresh($installed = true){
	global $root, $n;
	$r = $root.'/'.(++$n); mkdir($r); mkdir("$r/cron"); mkdir("$r/unit");
	$m = new Fake(null, ['base' => "$r/opt", 'data' => "$r/data", 'etc' => "$r/etc", 'backups' => "$r/bk", 'unit' => "$r/unit/m.service", 'cron' => "$r/cron/m"]);
	if($installed){ $m->install(); file_put_contents("$r/data/docs", 'originales'); }
	return $m;
}
function ok($cond, $what){ global $passed; if(!$cond){ echo "FALLO: $what\n"; exit(1); } $passed++; echo "ok  $what\n"; }
function fails($cb, $text){ try{ $cb(); }catch(Throwable $e){ return strpos($e->getMessage(), $text) !== false ?: print($e->getMessage()."\n") && false; } return false; }
function docs($m){ return file_get_contents($m->data.'/docs'); }

// ---- Instalación
$m = fresh(); $env = file_get_contents($m->etc.'/env');
ok($m->on && $m->cur === '30.1' && $m->state()['healthy'], 'instala y arranca');
ok(strpos(file_get_contents($m->base.'/panel/state.json'), substr($env, strpos($env, 'KEY=') + 4, 64)) === false, 'la clave no llega al estado del panel');
ok($m->downloads === 1 && !is_dir($m->base.'/releases/.partial') && strpos($env, "TYPESENSE_API_ADDRESS=127.0.0.1\n") && strpos($env, "TYPESENSE_PEERING_ADDRESS=127.0.0.1\n"), 'descarga una vez y solo escucha en local');
$m->deactivate(); ok(!$m->on && docs($m) === 'originales' && !is_file($m->cron), 'desactivar conserva los datos');
$m->latest = '30.2'; $m->install(); ok($m->on && $m->cur === '30.1' && file_get_contents($m->etc.'/env') === $env, 'reactivar conserva versión y clave');
$m = fresh(false); $m->bad_hash = true; ok(fails([$m, 'install'], 'MD5') && !is_file($m->unit) && !glob($m->base.'/releases/*/typesense*'), 'rechaza una descarga dañada');
$m->bad_hash = false; $m->install(); ok($m->on, 'reintenta tras un fallo');
$m = fresh(false); mkdir($m->etc); touch($m->etc.'/typesense-server.ini'); ok(fails([$m, 'install'], 'no creó este plugin'), 'respeta una instalación RPM');
$m = fresh(false); $m->crash = '30.1'; ok(fails([$m, 'install'], 'se cierra al arrancar') && in_array('systemctl stop typesense-server', $m->calls), 'no espera horas a un proceso que se cierra');
$m = fresh(false); file_put_contents($m->unit, 'ajeno'); ok(fails([$m, 'install'], 'no creó este plugin') && file_get_contents($m->unit) === 'ajeno', 'respeta un servicio ajeno');
$m = fresh(false); mkdir($m->data); touch($m->data.'/x'); ok(fails([$m, 'install'], 'ya contiene datos'), 'respeta datos ajenos');
$m = fresh(false); $m->port = 8107; ok(fails([$m, 'install'], '8107'), 'detecta el puerto ocupado');

// ---- Unidad de systemd
$m = fresh(); $new = file_get_contents($m->unit);
$old = Typesense_Manager::MARKER."\n".preg_replace('/^ProtectSystem=strict\n.*?(?=\n\[Install\])/ms', "ProtectSystem=full\n", substr($new, strlen(Typesense_Manager::MARKER) + 1));
ok(strpos($new, "\nProtectSystem=strict\nReadWritePaths=/var/lib/typesense\n") && hash('sha256', $old) === Typesense_Manager::OLD_UNITS[0] && !in_array(hash('sha256', $new), Typesense_Manager::OLD_UNITS, true), 'instala la unidad reforzada y reconoce la de 0.1.0');
file_put_contents($m->unit, $old); $m->check(); $m->service('start'); ok(file_get_contents($m->unit) === $old && $m->on, 'comprobar o iniciar algo ya en marcha no cambia la unidad');
$m->fail = ['systemctl start']; ok(fails(function() use ($m){ $m->service('restart'); }, 'configuración anterior') && file_get_contents($m->unit) === $old && $m->on, 'si la unidad nueva no arranca, vuelve la anterior');
$m->calls = []; $m->service('restart'); $c = array_values(preg_grep('/^systemctl (stop|daemon-reload|start)/', $m->calls));
ok(file_get_contents($m->unit) === $new && $m->on && docs($m) === 'originales' && $c === ['systemctl stop typesense-server', 'systemctl daemon-reload', 'systemctl start typesense-server'], 'reiniciar pone al día la unidad de 0.1.0');
file_put_contents($m->unit, $old); $m->deactivate(); $m->install(); ok(file_get_contents($m->unit) === $new && $m->on, 'reactivar también la pone al día');
file_put_contents($m->unit, $old."# mía\n"); $m->service('restart'); ok(file_get_contents($m->unit) === $old."# mía\n" && $m->on, 'respeta una unidad editada a mano');

// ---- Versión de Webuzo
foreach([['4.9.2'], ['4.9'], ['Webuzo version : 3.10.1'], ['Webuzo', 'v4.8.12']] as $old){ $m = fresh(false); $m->webuzo = $old; ok(fails([$m, 'install'], 'necesita Webuzo 4.9.3') && !is_file($m->unit) && !is_dir($m->data) && !$m->downloads && $m->state()['operation']['status'] === 'error', 'no instala en '.json_encode($old)); }
foreach([['4.9.3'], ['4.9.10'], ['Webuzo Version: 4.10'], ['', 'v5.0.0 '], ['4.9.3', '4.9.3']] as $new){ $m = fresh(false); $m->webuzo = $new; $m->install(); ok($m->on, 'instala en '.json_encode($new)); }
foreach([[], ['error'], ['PHP 7.4.33', 'Webuzo 4.9.3'], ['10.0.0.1 x 4.9.3']] as $odd){ $m = fresh(false); $m->webuzo = $odd; ok(fails([$m, 'install'], 'webuzo -v') && !is_file($m->unit), 'no instala si no puede confirmar la versión: '.json_encode($odd)); }
$m = fresh(); $m->deactivate(); $m->webuzo = []; $m->install(); $m->service('restart'); ok($m->on, 'una salida ilegible no deja sin servicio a quien ya lo tiene');
$m->webuzo = ['4.9.2']; ok(fails([$m, 'upgrade'], '4.9.3') && fails(function() use ($m){ $m->service('restart'); }, '4.9.3') && $m->on, 'en un Webuzo anterior no actualiza ni reinicia, y no lo detiene'); $m->service('stop'); ok(!$m->on, 'detener siempre se puede');

// ---- Actualización
$m = fresh(); ok(strpos($m->upgrade(), 'Ya tienes') === 0 && !$m->state()['backups'], 'sin versión nueva no hace nada');
$m->latest = '30.2'; $m->upgrade();
ok($m->cur === '30.2' && $m->on && docs($m) === 'originales', 'actualiza y conserva los datos');
$m->latest = '31.0'; $m->crash = '31.0';
ok(fails([$m, 'upgrade'], 'se restauró la versión 30.2') && $m->cur === '30.2' && $m->on && docs($m) === 'originales' && file_get_contents($m->data.'/db') === '30.2', 'versión que no arranca: restaura binario y datos');
$failed = array_values(array_filter($m->state()['backups'], function($b){ return $b['label'] === 'failed-upgrade'; }));
ok(count($failed) === 1 && fails(function() use ($m, $failed){ $m->restore($failed[0]['id']); }, 'fallida'), 'no permite restaurar datos de una actualización fallida');
$m = fresh(); $m->latest = '30.2'; $m->fail = ['cp -a'];
ok(fails([$m, 'upgrade'], 'cp -a') && $m->on && $m->cur === '30.1' && !$m->state()['backups'], 'si falla la copia, no actualiza y vuelve a arrancar');
$m = fresh(); $m->latest = '30.2'; $m->fail = ['runuser'];
ok(fails([$m, 'upgrade'], 'no funciona en este servidor') && $m->on && !in_array('systemctl stop typesense', $m->calls), 'binario incompatible: no detiene el servicio');

// ---- Copias
$m = fresh(); $m->backup(); $id = $m->state()['backups'][0]['id'];
file_put_contents($m->data.'/docs', 'cambiados'); $m->restore($id);
ok($m->on && docs($m) === 'originales' && count($m->state()['backups']) === 2, 'restaura y guarda el estado anterior');
file_put_contents($m->data.'/docs', 'actuales'); $m->fail = ['cp -a'];
ok(fails(function() use ($m, $id){ $m->restore($id); }, 'cp -a') && $m->on && docs($m) === 'actuales', 'restauración interrumpida: conserva los datos actuales');
$m->fail = ['systemctl start'];
ok(fails(function() use ($m, $id){ $m->restore($id); }, 'se recuperó el estado anterior') && $m->on && docs($m) === 'actuales', 'copia que no arranca: vuelve al estado anterior');
$before = count($m->state()['backups']); $m->calls = []; $m->delete_backup($id);
ok(count($m->state()['backups']) === $before - 1 && !is_dir($m->backups.'/'.$id) && !glob($m->backups.'/.deleting-*') && docs($m) === 'actuales' && $m->on && !in_array('systemctl stop typesense-server', $m->calls), 'borra solo la copia elegida, sin detener el servicio');
ok(fails(function() use ($m, $id){ $m->delete_backup($id); }, 'no existe') && fails(function() use ($m){ $m->delete_backup('../../data'); }, 'no válido') && is_dir($m->data), 'no borra copias inexistentes ni rutas ajenas');
$m->service('stop'); $m->backup(); ok(!$m->on, 'copiar un servicio detenido no lo arranca');
foreach(['../../etc', $id.';id', $id."\n", '', ['x']] as $bad){ ok(!Typesense_Manager::valid_backup_id($bad), 'rechaza id de copia '.json_encode($bad)); }
$h = fopen($m->base.'/lock', 'c'); flock($h, LOCK_EX); ok(fails([$m, 'backup'], 'en curso'), 'impide operaciones simultáneas'); fclose($h);

// ---- Desinstalación
$keep = $m;
$m = fresh(); $m->backup(); $r = dirname($m->base); $m->calls = [];
ok(fails(function() use ($m){ $m->uninstall(''); }, 'para confirmar') && fails(function() use ($m){ $m->uninstall(true); }, 'para confirmar') && $m->on && docs($m) === 'originales' && !$m->calls, 'sin confirmar no toca nada');
$m->fail = ['systemctl disable']; ok(fails(function() use ($m){ $m->uninstall('typesense'); }, 'systemctl disable') && docs($m) === 'originales' && count($m->state()['backups']) === 1, 'si no se puede detener, no borra nada');
$m->fail = ['rm -rf '.$m->etc]; ok(fails(function() use ($m){ $m->uninstall('typesense'); }, 'rm -rf') && is_file($m->unit) && $m->state()['operation']['status'] === 'error', 'si falla a medias, lo dice y permite reintentar');
touch($r.'/ajeno'); $msg = $m->uninstall('typesense');
ok(strpos($msg, 'se han borrado') && !$m->on && array_values(array_diff(scandir($r), ['.', '..'])) === ['ajeno', 'cron', 'unit'] && !glob($r.'/{cron,unit}/*', GLOB_BRACE) && in_array('userdel typesense', $m->calls), 'desinstalar borra todo lo del plugin y nada más');
$m->deactivate(); ok(!is_dir($m->base) && $m->state() === [], 'desactivar después no vuelve a crear carpetas');
$m->install(); ok($m->on && $m->state()['installed'], 'se puede instalar de nuevo');
$m->passwd = 'typesense:x:1001:1001::/home/typesense:/bin/bash'; $m->calls = []; $m->uninstall('typesense'); ok(!in_array('userdel typesense', $m->calls), 'conserva un usuario que no creó el plugin');
$m = fresh(false); mkdir($m->data); touch($m->data.'/x'); ok(fails(function() use ($m){ $m->uninstall('typesense'); }, 'no está instalado') && is_file($m->data.'/x') && !is_dir($m->base), 'no borra datos de otra instalación');

$m = $keep;

// ---- Claves
$with_backups = $m;
$in = ['description' => 'Tienda', 'collections' => 'tienda_*, blog', 'access' => 'write', 'days' => '0'];
$m = fresh(); $m->api->db['collections']['tienda_productos'] = ['name' => 'tienda_productos', 'num_documents' => 3, 'created_at' => 1, 'synonym_sets' => [], 'fields' => []]; $m->create_key($in); $st = $m->state(); $file = $m->base.'/panel/new-key-1.json';
ok($m->sent['collections'] === ['tienda_.*', 'blog'] && !isset($m->sent['expires_at']) && !in_array('collections:list', $m->sent['actions']) && !in_array('collections:*', $m->sent['actions']) && !in_array('*', $m->sent['actions']), 'crea la clave con los permisos justos');
ok($m->new_key($st)['value'] === 'SECRETO1' && strpos(json_encode($st), 'SECRETO') === false && !preg_grep('/SECRETO/', $m->calls), 'el valor solo está en su archivo, no en el estado ni en comandos');
ok($st['keys'][0]['prefix'] === 'SECR' && $st['keys'][0]['expires_at'] === 0 && $st['collections'] === ['tienda_productos'], 'guarda la lista de claves y colecciones');
ok(preg_grep('/^systemd-run .*--on-active=600 rm -f .*new-key-1\.json$/', $m->calls), 'programa el borrado del valor');
$old = $st; $old['new_key']['at'] -= 600; ok($m->new_key($old) === null, 'deja de mostrar el valor a los 10 minutos');
$m->create_key(['access' => 'search', 'days' => '30'] + $in);
ok(!is_file($file) && $m->new_key($m->state())['value'] === 'SECRETO2' && $m->sent['actions'] === ['documents:search'] && abs($m->sent['expires_at'] - time() - 2592000) < 5, 'otra clave reemplaza a la anterior en pantalla, con caducidad');
ok($m->new_key($m->state())['seconds'] > 595, 'informa del tiempo restante');
$m->forget_key(); ok($m->new_key($m->state()) === null && !glob($m->base.'/panel/new-key-*') && count($m->state()['keys']) === 2, 'retirar el valor no revoca la clave');
$m->delete_key('1'); ok(count($m->state()['keys']) === 1 && fails(function() use ($m){ $m->delete_key('1'); }, 'ya no existe') && fails(function() use ($m){ $m->delete_key('1/../x'); }, 'no válida'), 'revoca la clave elegida y rechaza otras');
foreach(['' , ',', 'a.*', '.*', 'a|b', 'a*b', 'a b', "a\n"."b", '(x)'] as $bad){ ok((function() use ($in, $bad){ try{ Typesense_Manager::key_spec(['collections' => $bad] + $in); return false; }catch(InvalidArgumentException $e){ return true; } })(), 'rechaza colecciones '.json_encode($bad)); }
ok(fails(function() use ($in){ Typesense_Manager::key_spec(['access' => '*'] + $in); }, 'permiso') && fails(function() use ($in){ Typesense_Manager::key_spec(['description' => "a\x07"] + $in); }, 'nombre') && fails(function() use ($in){ Typesense_Manager::key_spec(['days' => '9'] + $in); }, 'caducidad'), 'rechaza permiso, nombre y caducidad inválidos');
$m->create_key($in); $p = $m->base.'/panel/state.json'; $j = json_decode(file_get_contents($p), true);
$m->check(); ok(count(glob($m->base.'/panel/new-key-*')) === 1, 'la comprobación diaria respeta una clave reciente');
$j['new_key']['at'] -= 700; file_put_contents($p, json_encode($j)); $m->check();
ok(!glob($m->base.'/panel/new-key-*'), 'la comprobación diaria limpia un valor olvidado tras un reinicio');
$m->delete_key('3');
$s = $m->state(); $s['new_key_value'] = ['seconds' => 600, 'value' => 'SECRETO9', 'description' => 'T<b>', 'access' => 'write', 'collections' => ['tienda_.*']];
ob_start(); typesense_render($s); $html = ob_get_clean();
ok(strpos($html, 'SCOUT_PREFIX=tienda_') && strpos($html, 'TYPESENSE_API_KEY=SECRETO9') && strpos($html, 'T<b>') === false && strpos($html, 'Solo búsqueda</span></td>'), 'muestra la clave nueva y la configuración de Laravel');
$m->service('stop'); ok(count($m->state()['keys']) === 1 && fails(function() use ($m, $in){ $m->create_key($in); }, 'rechazada'), 'detenido: conserva la lista y no crea claves');

// ---- Colecciones, búsqueda y sinónimos
$m = fresh(); $api = $m->api;
$panel = function($m){ return json_decode(file_get_contents($m->base.'/panel/panel-key.json'), true); };
$k1 = $panel($m);
ok($m->state()['keys'] === [] && $api->db['keys'][$k1['id']]['actions'] === Typesense_Manager::PANEL_ACTIONS && strpos(json_encode($m->state()), $k1['value']) === false, 'crea la clave interna del panel y no la lista');
ok(!preg_grep('/:(create|update|upsert|delete|\*)$|^\*|^keys/', Typesense_Manager::PANEL_ACTIONS), 'la clave interna solo puede leer');
$m->check(); ok($panel($m) === $k1, 'la clave interna se conserva entre operaciones');
$api->db['keys'] = []; $m->check(); $k2 = $panel($m); ok($k2['value'] !== $k1['value'] && count($api->db['keys']) === 1, 'si una copia restaurada no la tiene, se crea otra');
$api->db['keys'][950] = ['id' => 950, 'value' => 'PANL950'] + $api->db['keys'][$k2['id']]; $m->check(); ok(array_keys($api->db['keys']) === [$k2['id']], 'retira claves internas sobrantes de una copia');

$schema = '{"name":"tienda","fields":[{"name":"nombre","type":"string","locale":"es"},{"name":"precio","type":"float"},{"name":"vec","type":"float[]","num_dim":3,"embed":{"from":["nombre"]}}],"metadata":{}}';
$m->data(['op' => 'create-collection', 'schema' => $schema]);
ok(isset($api->db['collections']['tienda']) && $m->state()['collections'] === ['tienda'], 'crea una colección desde su esquema');
ok(fails(function() use ($m, $schema){ $m->data(['op' => 'create-collection', 'schema' => $schema]); }, 'already exists') && $m->state()['operation']['status'] === 'error', 'muestra el motivo que da Typesense');
$field = function($name) use ($api){ $f = array_column($api->db['collections']['tienda']['fields'], null, 'name'); return isset($f[$name]) ? $f[$name] : null; };
$m->data(['op' => 'save-field', 'collection' => 'tienda', 'name' => 'marca', 'type' => 'string', 'facet' => '1', 'optional' => '1']);
ok($field('marca')['facet'] && $field('marca')['optional'] && count($m->sent['fields']) === 1 && !isset($m->sent['fields'][0]['sort']), 'añade un campo');
$m->data(['op' => 'save-field', 'collection' => 'tienda', 'name' => 'nombre', 'type' => 'string', 'sort' => '1']);
ok($m->sent['fields'][0] === ['name' => 'nombre', 'drop' => true] && $field('nombre')['sort'] === true && $field('nombre')['locale'] === 'es', 'cambia un campo y conserva lo que no se edita');
ok(in_array(3600, $m->timeouts, true), 'espera lo necesario a un cambio de esquema');
ok(fails(function() use ($m){ $m->data(['op' => 'save-field', 'collection' => 'tienda', 'name' => 'vec', 'type' => 'float[]']); }, 'vectores') && $field('vec'), 'no toca campos con modelo, para no perder sus credenciales');
$m->data(['op' => 'drop-field', 'collection' => 'tienda', 'name' => 'marca']); ok($field('marca') === null, 'quita un campo');

$m->data(['op' => 'create-set', 'set' => 'ropa']); $m->data(['op' => 'create-set', 'set' => 'otro']);
$m->data(['op' => 'save-synonym', 'set' => 'ropa', 'kind' => 'multi', 'synonyms' => " playera, camiseta\npolera,playera "]);
$item = reset($api->db['sets']['ropa']); ok($item['synonyms'] === ['playera', 'camiseta', 'polera'] && $item['root'] === '', 'guarda sinónimos sin repetir');
ok(fails(function() use ($m){ $m->data(['op' => 'create-set', 'set' => 'ropa']); }, 'Ya existe') && count($api->db['sets']['ropa']) === 1, 'crear un conjunto repetido no vacía el existente');
$api->db['sets']['ropa'][$item['id']]['locale'] = 'es';
$m->data(['op' => 'save-synonym', 'set' => 'ropa', 'id' => $item['id'], 'kind' => 'one-way', 'root' => 'calzado', 'synonyms' => 'tenis']);
ok(count($api->db['sets']['ropa']) === 1 && $api->db['sets']['ropa'][$item['id']]['root'] === 'calzado' && $api->db['sets']['ropa'][$item['id']]['locale'] === 'es', 'cambia los sinónimos y conserva el idioma');
$m->data(['op' => 'save-synonym', 'set' => 'ropa', 'kind' => 'multi', 'synonyms' => 'playera,camiseta']);
$api->db['collections']['tienda']['synonym_sets'] = ['otro', 'borrado'];
$m->data(['op' => 'link-set', 'set' => 'ropa', 'collections' => ['tienda']]);
ok($api->db['collections']['tienda']['synonym_sets'] === ['otro', 'ropa'], 'vincula conservando los demás conjuntos y sin los que ya no existen');

$api->db['docs']['tienda'] = [['id' => '1', 'nombre' => 'Camiseta <b>roja</b>', 'precio' => 10.5, 'vec' => [1, 2, 3]], ['id' => '2', 'nombre' => 'Gorra', 'precio' => 5]];
// ---- Memoria
$w = fresh(); $path = $w->etc.'/env'; $conf = $w->unit.'.d/memory.conf'; $env = file_get_contents($path);
$stops = function() use ($w){ return count(preg_grep('/^systemctl stop/', $w->calls)); };
ok(strpos($env, "\nTYPESENSE_MEMORY_USED_MAX_PERCENTAGE=93\n") && $w->state()['memory'] === ['guard' => true, 'limit_mb' => 0, 'total_mb' => 8192, 'reserve_mb' => 500], 'una instalación nueva rechaza datos con poca memoria');
$n0 = $stops(); $w->memory(['guard' => '1', 'limit' => '']); ok($stops() === $n0 && !is_file($conf), 'sin cambios no reinicia');
$w->memory(['guard' => '0', 'limit' => '3,5']); $now = file_get_contents($path);
ok($now === str_replace("TYPESENSE_MEMORY_USED_MAX_PERCENTAGE=93\n", '', $env) && strpos(file_get_contents($conf), "\nMemoryMax=3584M\n") && $w->on && $stops() === $n0 + 1 && in_array('systemctl daemon-reload', array_slice($w->calls, -12), true), 'quita la protección sin tocar la clave, pone el tope y reinicia');
file_put_contents($path, $now.'TYPESENSE_MEMORY_USED_MAX_PERCENTAGE=97'); $w->memory(['guard' => '1', 'limit' => '4']);
ok(file_get_contents($path) === $now.'TYPESENSE_MEMORY_USED_MAX_PERCENTAGE=97' && $w->state()['memory']['limit_mb'] === 4096 && $w->state()['memory']['reserve_mb'] === 245, 'respeta un porcentaje puesto a mano');
ok(fails(function() use ($w){ $w->memory(['guard' => '1', 'limit' => '7.8']); }, 'tiene 8 GB') && fails(function() use ($w){ $w->memory(['guard' => '1', 'limit' => '2.4']); }, 'ya usa 2 GB. Pon al menos 2.5 GB') && $w->on, 'rechaza un tope que no cabe o que es menor que lo que usa');
$bad = 0; foreach(['0.4', '-1', '1.25', 'x', "2\nExecStart=/x", '1e3', ['1']] as $v){ try{ Typesense_Manager::memory_spec(['guard' => '1', 'limit' => $v]); }catch(InvalidArgumentException $e){ $bad++; } } ok($bad === 7, 'rechaza topes mal escritos');
$old = [file_get_contents($path), file_get_contents($conf)]; $w->fail = ['systemctl start'];
ok(fails(function() use ($w){ $w->memory(['guard' => '0', 'limit' => '5']); }, 'restauraron') && [file_get_contents($path), file_get_contents($conf)] === $old && $w->on, 'si no arranca, vuelve a los límites anteriores');
$w->health = '{"ok":true,"resource_error":"OUT_OF_MEMORY"}'; $w->check(); ok($w->state()['rejecting'] === true && $w->state()['healthy'], 'avisa cuando Typesense rechaza datos'); $w->health = '{}';
$w->service('stop'); $w->memory(['guard' => '1', 'limit' => '']); ok(!$w->on && !is_file($conf), 'detenido: aplica el cambio sin arrancar, y sin tope borra el archivo');
$line = '2026-12-22T10:00:00+0000 srv systemd[1]: typesense-server.service: ';
$w->journal = [$line."Failed with result 'oom-kill'.", $line.'Start request repeated too quickly.']; $w->check(); $killed = $w->state()['oom'];
$w->journal[] = $line.'Deactivated successfully.'; $w->check(); $stopped = $w->state()['oom'];
$w->journal = ["2026-12-22T10:00:00+0000 srv typesense-server[9]: buscan oom-kill"]; $w->check(); ok($killed && !$stopped && !$w->state()['oom'], 'distingue un cierre por falta de memoria de una parada normal');
$w->service('start'); $w->memory(['guard' => '1', 'limit' => '4']); $w->uninstall('typesense'); ok(!file_exists(dirname($conf)), 'desinstalar borra también el tope');
$r = $m->read_memory(); ok($r['total'] === 8589934592.0 && $r['typesense'] === 2147483648.0 && $r['limit'] === 0, 'lee la memoria del servidor y la de Typesense');
foreach($api->db['keys'] as &$k){ $k['actions'] = array_diff($k['actions'], ['metrics.json:list']); } unset($k);
$r = $m->read_stats(); ok($r['memory'] === null && isset($r['documents']), 'una clave del panel sin ese permiso no rompe las estadísticas');
$m->check();
ok($m->read_memory() !== null, 'buscar actualizaciones renueva el permiso');

for($i = 3; $i < 15; $i++){ $api->db['docs']['tienda'][] = ['id' => (string) $i, 'nombre' => 'Gorra '.$i, 'precio' => $i]; }
$writes = count(preg_grep('/^(POST keys|PUT|PATCH|DELETE)/', $api->log));
$r = $m->read_search(['name' => 'tienda', 'q' => 'playera']);
ok($r['found'] === 1 && $m->sent['searches'][0]['query_by'] === 'nombre' && $m->sent['searches'][0]['exclude_fields'] === 'vec', 'busca en los campos de texto, aplica sinónimos y omite vectores');
$typesense_token = 't';
$html = typesense_view($m, ['view' => 'results', 'name' => 'tienda', 'q' => 'playera'], false);
ok(strpos($html, '<mark>Camiseta</mark> &lt;b&gt;roja') && strpos($html, '<b>') === false, 'resalta la coincidencia y escapa el documento');
$html = typesense_view($m, ['view' => 'results', 'name' => 'tienda', 'q' => '', 'page' => '2'], false);
ok(strpos($html, '14 resultados') && strpos($html, 'Página 2 de 2') && substr_count($html, '<li>') === 4, 'pagina los resultados');
ok(strpos(typesense_view($m, ['view' => 'results', 'name' => 'tienda', 'filter_by' => 'malo'], false), 'Could not parse'), 'explica un filtro incorrecto');
foreach([['stats'], ['collections'], ['collection', 'name' => 'tienda', 'field' => 'nombre'], ['search', 'name' => 'tienda'], ['sets'], ['set', 'set' => 'ropa', 'item' => $item['id']]] as $q){
	$html = typesense_view($m, ['view' => $q[0]] + $q, false);
	$even = true; foreach(['div', 'form', 'details', 'fieldset', 'dl', 'table', 'span', 'button'] as $t){ $even = $even && preg_match_all("/<$t\b/", $html) === substr_count($html, "</$t>"); }
	ok($even && strpos($html, 'tsp-fault') === false, 'vista '.$q[0].' correcta');
}
ok(count(preg_grep('/^(POST keys|PUT|PATCH|DELETE)/', $api->log)) === $writes, 'ver datos no cambia nada en Typesense');
$html = typesense_view($m, ['view' => 'stats'], false); ok(substr_count($html, 'tsp-tile"') === 4 && strpos($html, 'Búsquedas por segundo') && strpos($html, 'Procesador') === false, 'las estadísticas muestran solo contenido y actividad');
$api->db['collections']['<img src=x>'] = ['name' => '<img src=x>', 'fields' => [['name' => '"><script>', 'type' => 'string']]] + $api->db['collections']['tienda'];
$html = ''; foreach([['collections'], ['collection', 'name' => '<img src=x>'], ['search'], ['sets'], ['set', 'set' => 'ropa']] as $q){ $html .= typesense_view($m, ['view' => $q[0]] + $q, false); }
ok(strpos($html, '<img') === false && strpos($html, '<script') === false, 'escapa nombres creados fuera del panel'); unset($api->db['collections']['<img src=x>']);
ok(strpos(typesense_view($m, ['view' => 'collection', 'name' => '..'], false), 'no es válido') && strpos(typesense_view($m, ['view' => 'x'], false), 'no existe') && strpos(typesense_view($m, ['view' => ['a']], false), 'no existe'), 'rechaza vistas y nombres manipulados');
$m->data(['op' => 'delete-set', 'set' => 'ropa']); ok(!isset($api->db['sets']['ropa']) && $api->db['collections']['tienda']['synonym_sets'] === ['otro'], 'borrar un conjunto lo desvincula antes');
$m->data(['op' => 'delete-collection', 'name' => 'tienda']); ok(!$api->db['collections'], 'borra una colección');
foreach([
	['op' => 'x'], ['op' => 'create-collection', 'schema' => '{mal'], ['op' => 'create-collection', 'schema' => '{"name":"a b","fields":[{}]}'], ['op' => 'create-collection', 'schema' => '{"name":"a","fields":[]}'],
	['op' => 'delete-collection', 'name' => '..'], ['op' => 'delete-collection', 'name' => "a\nb"], ['op' => 'delete-collection', 'name' => ['a']], ['op' => 'save-field', 'collection' => 'a', 'name' => 'id', 'type' => 'string'],
	['op' => 'save-field', 'collection' => 'a', 'name' => 'b', 'type' => 'sql'], ['op' => 'save-field', 'collection' => 'a', 'name' => 'b', 'type' => 'int32', 'infix' => '1'], ['op' => 'create-set', 'set' => '../keys'],
	['op' => 'save-synonym', 'set' => 'a', 'kind' => 'multi', 'synonyms' => 'una'], ['op' => 'save-synonym', 'set' => 'a', 'kind' => 'one-way', 'synonyms' => 'una'], ['op' => 'link-set', 'set' => 'a', 'collections' => [['x']]],
] as $bad){ ok((function() use ($bad){ try{ Typesense_Manager::data_spec($bad); return false; }catch(InvalidArgumentException $e){ return true; } })(), 'rechaza '.json_encode($bad)); }
$m->service('stop'); ok(strpos(typesense_view($m, ['view' => 'collections'], false), 'no responde'), 'detenido: lo explica en lugar de fallar');
unlink($m->base.'/panel/panel-key.json'); ok(strpos(typesense_view($m, ['view' => 'stats'], false), 'Buscar actualizaciones'), 'sin clave interna: dice cómo recuperarla');
$queried = $m;

$m = $with_backups;

// ---- Panel y CLI
ok(typesense_cli(['otro' => 1]) === ['otro' => 1], 'no interrumpe comandos de otros plugins');
$tok = str_repeat('a', 64); $_COOKIE['webuzo_typesense_csrf'] = $tok;
$_SERVER['HTTP_HOST'] = 'srv:2005'; $_SERVER['HTTP_ORIGIN'] = 'https://srv:2005';
$_POST = ['ts_token' => $tok, 'ts_action' => 'upgrade'];
ok(typesense_handle_post($tok)[0] === 'ok' && count($bg) === 1 && strpos($bg[0], '--typesense-upgrade'), 'acción válida lanza el comando');
$_SERVER['HTTP_ORIGIN'] = 'https://srv'; ok(typesense_handle_post($tok)[0] === 'error' && count($bg) === 1, 'rechaza otro origen');
$_SERVER['HTTP_ORIGIN'] = 'https://srv:2005'; $_POST['ts_token'] = 'b'; ok(typesense_handle_post($tok)[0] === 'error', 'rechaza un token incorrecto');
$_POST = ['ts_token' => $tok, 'ts_action' => 'deactivate']; ok(typesense_handle_post($tok)[0] === 'error', 'rechaza acciones no permitidas');
$_POST = ['ts_token' => $tok, 'ts_action' => 'restore', 'ts_backup' => 'x; id']; ok(typesense_handle_post($tok)[0] === 'error' && count($bg) === 1, 'rechaza una copia manipulada');
$_POST['ts_action'] = 'delete-backup'; ok(typesense_handle_post($tok)[0] === 'error' && count($bg) === 1, 'rechaza borrar una copia manipulada');
$_POST['ts_backup'] = $id; ok(typesense_handle_post($tok)[0] === 'ok' && strpos($bg[1], '--typesense-delete-backup='.$id), 'borrar una copia lanza el comando correcto');
$_POST = ['ts_token' => $tok, 'ts_action' => 'create-key', 'ts_description' => 'Mi; "app"', 'ts_collections' => 'a_*', 'ts_access' => 'write', 'ts_days' => '0'];
ok(typesense_handle_post($tok)[0] === 'ok' && preg_match('/--typesense-create-key=([\w-]+)/', $bg[2], $x) && json_decode(base64_decode(strtr($x[1], '-_', '+/')), true)['description'] === 'Mi; "app"', 'envía los datos del formulario codificados');
$_POST['ts_collections'] = '.*'; ok(typesense_handle_post($tok)[0] === 'error' && count($bg) === 3, 'el panel rechaza colecciones inválidas');
$_POST = ['ts_token' => $tok, 'ts_action' => 'delete-key', 'ts_backup' => '1;id']; ok(typesense_handle_post($tok)[0] === 'error' && count($bg) === 3, 'el panel rechaza una clave manipulada');
$_POST = ['ts_token' => $tok, 'ts_action' => 'data', 'ts_d' => ['op' => 'delete-collection', 'name' => "o'h; id"]];
ok(typesense_handle_post($tok)[0] === 'ok' && preg_match("/ '?\"?--typesense-data=([\\w-]+)/", $bg[3], $x) && typesense_decode_args($x[1]) === $_POST['ts_d'], 'envía los cambios de datos codificados');
$before = $_POST; $_POST = ['ts_token' => $tok, 'ts_action' => 'uninstall', 'ts_confirm' => 'si']; ok(typesense_handle_post($tok)[0] === 'error' && count($bg) === 4, 'el panel no desinstala sin la palabra');
$_POST['ts_confirm'] = ' Typesense '; ok(typesense_handle_post($tok)[0] === 'ok' && strpos(array_pop($bg), '--typesense-uninstall=typesense'), 'con la palabra, lanza la desinstalación'); $_POST = $before;
$_POST['ts_d'] = ['op' => 'create-set', 'set' => '../x']; ok(typesense_handle_post($tok)[0] === 'error' && count($bg) === 4, 'el panel rechaza cambios no válidos');
$_POST = ['ts_token' => $tok, 'ts_action' => 'memory', 'ts_guard' => '1', 'ts_limit' => '4']; ok(typesense_handle_post($tok)[0] === 'ok' && preg_match('/--typesense-memory=([\w-]+)/', array_pop($bg), $x) && typesense_decode_args($x[1]) === ['guard' => '1', 'limit' => '4'], 'envía los límites de memoria');
$_POST = ['ts_token' => $tok, 'ts_action' => 'memory', 'ts_limit' => '4;id']; ok(typesense_handle_post($tok)[0] === 'error' && count($bg) === 4, 'el panel rechaza un tope no válido');
$_POST = ['ts_token' => $tok, 'ts_q' => ['view' => 'stats']]; ok(strpos(typesense_handle_query($queried, $tok), '<div id="tsp-fragment">') === 0, 'responde a las consultas del panel');
$_POST['ts_token'] = 'b'; ok(strpos(typesense_handle_query($queried, $tok), 'no se pudo verificar'), 'rechaza consultas sin verificar');
$_POST = []; $W = new class { public $c = []; function wexec($c){ $this->c[] = $c; } }; $n = count($bg); $hooks['off'](); $first_way = count($W->c) === 1 && count($bg) === $n;
$W = new stdClass; $globals['web_admin'] = sys_get_temp_dir().'/no-existe'; $hooks['off'](); ok($first_way && strpos(array_pop($bg), '--typesense-deactivate'), 'desactiva con wexec() y también sin él');
ob_start(); typesense_admin(); $html = ob_get_clean(); ok(strpos($html, 'Instalar</button>') && strpos($html, '<template id="tsp-removed">') && strpos($html, 'Webuzo 4.9.3 o superior'), 'muestra la pantalla sin instalar');
$absent = function(array $op, $notice = null){ global $typesense_notice; $typesense_notice = $notice; ob_start(); typesense_render(['operation' => $op]); $typesense_notice = null; return preg_replace('#<(style|script)>.*?</\1>#s', '', ob_get_clean()); };
$html = $absent(['name' => 'install', 'status' => 'running', 'message' => 'Descargando', 'percent' => 30, 'at' => time()]);
ok(strpos($html, 'Instalando Typesense</h2>') && substr_count($html, 'data-state="done"') === 2 && strpos($html, 'aria-current="step"><span>Descarga<') && strpos($html, 'value="30"') && strpos($html, 'tsp-do-install') === false, 'al instalar muestra los pasos hechos y el actual');
$html = $absent(['name' => 'install', 'status' => 'running', 'message' => 'Empezando', 'percent' => 1, 'at' => time()]); ok(strpos($html, 'aria-current="step"><span>Usuario') && !strpos($html, 'data-state="done"'), 'al empezar marca el primer paso');
$html = $absent(['name' => 'install', 'status' => 'error', 'message' => 'Sin <b>red', 'at' => time()]); ok(strpos($html, 'Sin &lt;b&gt;red') && preg_match('/id="tsp-do-install"[^>]*(?<!disabled)>/', $html) && strpos($html, '<template') === false, 'si falla la instalación, dice el motivo y deja reintentar');
$html = $absent(['name' => 'uninstall', 'status' => 'error', 'message' => 'x', 'at' => time()]); ok(strpos($html, 'tsp-do-uninstall') && strpos($html, 'tsp-do-install') === false, 'si la desinstalación queda a medias, deja repetirla');
$_POST = ['ts_action' => 'install']; ob_start(); $typesense_notice = ['ok', '']; typesense_render([]); $typesense_notice = null; $html = ob_get_clean(); $_POST = []; ok(strpos($html, 'Solicitud enviada.') && strpos($html, '<progress aria-label="Progreso"></progress>'), 'al pedir la instalación muestra ya la espera');

$s = $m->state(); $s['latest'] = '30.2'; $s['logs'] = ['<script>alert(1)</script>'];
ob_start(); typesense_render($s); $html = ob_get_clean();
ok(strpos($html, 'Actualizar a 30.2') && strpos($html, 'Restaurar') && strpos($html, '<script>alert') === false, 'muestra versión nueva y copias, y escapa el registro');
ok(strpos($html, 'data-level="I"') && strpos($html, '>Funcionando<') === false && strpos($html, 'data-tone="off">Detenido<'), 'la cabecera dice el estado real');
$s['healthy'] = true; $s['active'] = true; $s['logs'] = ['2026-12-15T14:48:03-0700 h typesense-server[7]: E20261215 14:48:03.642379 7 raft_server.cpp:815] Node not ready'];
$s['operation'] = ['name' => 'backup', 'status' => 'running', 'message' => 'Copiando', 'percent' => 55, 'at' => time()];
ob_start(); typesense_render($s); $html = ob_get_clean();
ok(strpos($html, 'Creando una copia</span></h2>') && strpos($html, 'value="55"') && !preg_match('/id="tsp-do-[^>]*(?<!disabled)>/', $html), 'durante una operación muestra el progreso y bloquea las acciones');
ok(strpos($html, 'datetime="2026-12-15T21:48:03Z"') && strpos($html, '<li data-level="E">') && strpos($html, '<span>Node not ready</span>'), 'interpreta hora y nivel del registro');
$s['operation']['at'] = time() - 3600; ob_start(); typesense_render($s); $html = ob_get_clean();
ok(strpos($html, 'Sin novedades') && !strpos($html, '" disabled>'), 'una operación interrumpida no bloquea la pantalla para siempre');
$html = preg_replace('#<(style|script)>.*?</\1>#s', '', $html);
ok(substr_count($html, 'role="tabpanel"') === 8 && substr_count($html, 'hidden="until-found"') === 7 && substr_count($html, '<div') === substr_count($html, '</div>') && substr_count($html, '<section') === substr_count($html, '</section>'), 'ocho pestañas, una visible y etiquetas equilibradas');
if(isset($argv[1])){ file_put_contents($argv[1], '<!DOCTYPE html><meta charset="utf-8">'.$html); }

// ---- PHP 7.4 (Webuzo 4.9.3): nada que solo exista en PHP 8
$new_tokens = ['T_MATCH', 'T_NULLSAFE_OBJECT_OPERATOR', 'T_ATTRIBUTE', 'T_ENUM', 'T_READONLY', 'T_PIPE'];
$new_functions = ['str_contains', 'str_starts_with', 'str_ends_with', 'get_debug_type', 'get_resource_id', 'fdiv', 'preg_last_error_msg', 'array_is_list', 'fsync', 'fdatasync', 'enum_exists', 'json_validate', 'mb_str_pad', 'str_increment', 'str_decrement', 'array_find', 'array_find_key', 'array_any', 'array_all', 'array_first', 'array_last', 'mb_trim', 'mb_ltrim', 'mb_rtrim', 'mb_ucfirst', 'mb_lcfirst', 'http_get_last_response_headers', 'curl_upkeep', 'ini_parse_quantity'];
$bad = [];
foreach(glob(__DIR__.'/../{*.php,{lang,lib}/*.php}', GLOB_BRACE) as $file){
	$src = file_get_contents($file); $code = '';
	foreach(token_get_all($src) as $t){
		if(!is_array($t)){ $code .= $t; continue; }
		if(in_array(token_name($t[0]), $new_tokens, true) || $t[0] === T_STRING && in_array(strtolower($t[1]), $new_functions, true)){ $bad[] = basename($file).':'.$t[2].' '.$t[1]; }
		$code .= in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true) ? ' ' : ($t[0] === T_CONSTANT_ENCAPSED_STRING || $t[0] === T_ENCAPSED_AND_WHITESPACE ? "''" : $t[1]);
	}
	foreach([
		'catch sin variable' => '/catch\s*\([^$)]*\)/', 'coma final en parámetros' => '/function\s*&?\w*\s*\([^()]*,\s*\)/', 'coma final en use' => '/\buse\s*\([^()]*,\s*\)/',
		'tipo unión o mixed' => '/(function[^{;]*[(,:]\s*\??\w+\|\w+|[(,]\s*mixed\s+\$|:\s*(mixed|static|never)\s*\{)/', 'promoción en constructor' => '/__construct\s*\([^)]*\b(public|private|protected)\b/',
		'throw como expresión' => '/(\?\?|\?:|[?:]|=>|&&|\|\|)\s*throw\b/', 'argumento con nombre' => '/[(,]\s*[a-z_]\w*\s*:(?!:)/i', 'callable de primera clase' => '/\(\.\.\.\)/', '$objeto::class' => '/\$\w+::class/',
	] as $what => $regex){ if(preg_match($regex, $code, $x)){ $bad[] = basename($file).': '.$what.' '.$x[0]; } }
}
echo implode("\n", $bad); ok(!$bad, 'sin sintaxis ni funciones exclusivas de PHP 8');

// ---- Idiomas
$es = include __DIR__.'/../lang/es.php'; $keys = []; $bad = [];
foreach(glob(__DIR__.'/../{*.php,lib/*.php}', GLOB_BRACE) as $file){
	$toks = array_values(array_filter(token_get_all(file_get_contents($file)), function($t){ return !is_array($t) || $t[0] !== T_WHITESPACE; }));
	foreach($toks as $i => $t){
		if(is_array($t) && $t[1] === 'typesense_t' && $toks[$i + 1] === '('){
			// El texto puede ser una elección entre dos: todas las cadenas hasta la coma
			for($j = $i + 2, $d = 0; $d >= 0 && ($d || $toks[$j] !== ','); $j++){
				$c = $toks[$j];
				if($c === '(' || $c === '['){ $d++; }elseif($c === ')' || $c === ']'){ $d--; }
				elseif($j === $i + 2 && is_array($c) && $c[0] === T_CONSTANT_ENCAPSED_STRING){ $keys[eval('return '.$c[1].';')] = 1; }
			}
		}
	}
}
foreach($keys as $k => $x){ if(!isset($es[$k])){ $bad[] = "falta: $k"; } }
foreach($es as $k => $v){ if(!isset($keys[$k])){ $bad[] = "sobra: $k"; } if(preg_match_all('/%./', $k, $a) !== preg_match_all('/%./', $v, $b) || $a != $b || strpos($k, '{date}') !== false && strpos($v, '{date}') === false){ $bad[] = "datos: $k"; } }
echo implode("\n", $bad); ok(count($keys) > 200 && !$bad, 'todos los textos tienen traducción, con los mismos datos');

$_COOKIE['webuzo_typesense_lang'] = '../x'; ok(typesense_lang('../x') === 'en' && typesense_lang('es') === 'es', 'un idioma desconocido queda en inglés');
$php = PHP_BINARY; $code = 'function __($s){} $_COOKIE = %s; require "'.str_replace('\\', '/', dirname(__DIR__)).'/lib/i18n.php"; echo typesense_lang();';
$first = function($cookie) use ($code){ $f = tempnam(sys_get_temp_dir(), 'ts'); file_put_contents($f, '<?php '.sprintf($code, var_export($cookie, true))); $o = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($f)); unlink($f); return $o; };
ok($first([]) === 'en' && $first(['webuzo_typesense_lang' => 'es']) === 'es' && $first(['webuzo_typesense_lang' => ['es']]) === 'en', 'por defecto en inglés; la cookie elige otro');

// Una tarea de root (en inglés) se lee en el idioma de cada persona, también el motivo anidado
typesense_lang('en');
$parts = json_decode(json_encode(typesense_message_parts(typesense_t('The update failed and version %s was restored. Reason: %s', '30.1', typesense_t('Not enough space in %s: %s MB free are needed.', '/opt', 12)))), true);
typesense_lang('es'); $msg = typesense_op_message(['message' => 'x', 'parts' => $parts]);
ok($msg === 'Falló la actualización y se restauró la versión 30.1. Motivo: Espacio insuficiente en /opt: se necesitan 12 MB libres.', 'el resultado de una tarea se traduce al leerlo');
ok(typesense_op_message(['message' => 'Copia creada: x']) === 'Copia creada: x', 'los resultados guardados por versiones anteriores se muestran tal cual');

typesense_lang('en'); $s['operation'] = null; ob_start(); typesense_render($s); $html = ob_get_clean();
$html = str_replace('Español', '', preg_replace('#<(style|script)>.*?</\1>#s', '', $html));
ok(strpos($html, '>Running<') && strpos($html, 'lang="en"') && !preg_match('/[áéíóúñ¿«]/u', $html), 'la pantalla en inglés no mezcla idiomas');

$info = json_decode(file_get_contents(__DIR__.'/../info.json'), true);
$head = file_get_contents(__DIR__.'/../typesense.php'); $license = file_get_contents(__DIR__.'/../LICENSE');
ok(strpos($head, "\nVersion: ".$info['version']."\n") && strpos($head, "\nLicense: MIT\n") && strpos($license, 'MIT License') === 0 && strpos($license, 'Copyright (c) 2026'), 'la versión coincide en info.json y la cabecera, y la licencia acompaña al plugin');
ok(strpos($html, 'Developed by <a href="https://github.com/ramplas" target="_blank" rel="noopener noreferrer">Ramplas</a></p>'), 'muestra el autor con su enlace');

echo "\n$passed comprobaciones correctas\n";
