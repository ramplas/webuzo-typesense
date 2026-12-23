<?php
/*
Plugin Name: Typesense
Version: 0.2.0
Description: Install, update, back up and manage Typesense
License: MIT
*/

include_once(__DIR__.'/lib/i18n.php');
include_once(__DIR__.'/lib/manager.php');
include_once(__DIR__.'/lib/screen.php');
include_once(__DIR__.'/lib/screen_keys.php');
include_once(__DIR__.'/lib/screen_data.php');
include_once(__DIR__.'/lib/screen_uninstall.php');
include_once(__DIR__.'/lib/screen_install.php');

register_activation_hook(__FILE__, 'typesense_activation');
function typesense_activation(){
	$taskID = task_get_current();
	if(empty($taskID)){
		$taskID = task_create('activating_typesense', __('The task has been started'));
		task_start($taskID);
	}
	typesense_bg('install');
}

register_deactivation_hook(__FILE__, 'typesense_deactivation');
function typesense_deactivation(){
	global $globals, $W;

	$taskID = task_get_current();
	if(empty($taskID)){
		$taskID = task_create('deactivating_typesense', __('The task has been started'));
		task_start($taskID);
	}

	// Wait until it finishes: afterwards the plugin is no longer loaded. The Webuzo sample
	// uses wexec(), but not every version exposes it.
	$done = true;
	if(is_callable([$W, 'wexec'])){
		$W->wexec('/usr/local/emps/bin/php /usr/local/webuzo/cli.php --typesense-deactivate');
	}else{
		typesense_bg('deactivate');
		$link = $globals['web_admin'].'/typesense/images';
		for($i = 0; $i < 90 && is_link($link); $i++){
			sleep(1);
			clearstatcache();
		}
		$done = !is_link($link);
	}
	task_update($taskID, $done ? 'Completed' : typesense_t('Typesense may still be running. Stop it over SSH as root: systemctl disable --now typesense-server'), 100);
	return true;
}

function typesense_bg($command, $value = null){
	$arg = '--typesense-'.$command.($value === null ? '' : '='.$value);
	root_bg_exec('/usr/local/emps/bin/php /usr/local/webuzo/cli.php '.escapeshellarg($arg));
}

// Form data as a single argument: JSON in base64url. Never secrets:
// any user on the server can see the arguments of a process.
function typesense_encode_args(array $input){
	return rtrim(strtr(base64_encode(json_encode($input)), '+/', '-_'), '=');
}

function typesense_decode_args($value){
	return (array) json_decode((string) base64_decode(strtr((string) $value, '-_', '+/')), true);
}

add_filter('cli_end', 'typesense_cli');
function typesense_cli($args){
	global $globals;

	if(isset($args['typesense-install'])){
		include(__DIR__.'/install.php');
		exit(1);
	}

	if(isset($args['typesense-deactivate'])){
		$code = typesense_run_cli(function($m){ return $m->deactivate(); });
		$web = $globals['web_admin'].'/typesense';
		if(is_link($web.'/images')){
			unlink($web.'/images');
		}
		if(is_dir($web)){
			@rmdir($web);
		}
		exit($code);
	}

	if(isset($args['typesense-restore'])){
		$id = $args['typesense-restore'];
		exit(typesense_run_cli(function($m) use ($id){ return $m->restore($id); }));
	}

	if(isset($args['typesense-delete-backup'])){
		$id = $args['typesense-delete-backup'];
		exit(typesense_run_cli(function($m) use ($id){ return $m->delete_backup($id); }));
	}

	if(isset($args['typesense-create-key'])){
		$input = typesense_decode_args($args['typesense-create-key']);
		exit(typesense_run_cli(function($m) use ($input){ return $m->create_key($input); }));
	}

	if(isset($args['typesense-memory'])){
		$input = typesense_decode_args($args['typesense-memory']);
		exit(typesense_run_cli(function($m) use ($input){ return $m->memory($input); }));
	}

	if(isset($args['typesense-data'])){
		$input = typesense_decode_args($args['typesense-data']);
		exit(typesense_run_cli(function($m) use ($input){ return $m->data($input); }));
	}

	if(isset($args['typesense-delete-key'])){
		$id = (string) $args['typesense-delete-key'];
		exit(typesense_run_cli(function($m) use ($id){ return $m->delete_key($id); }));
	}

	if(isset($args['typesense-uninstall'])){
		$confirm = $args['typesense-uninstall'];
		exit(typesense_run_cli(function($m) use ($confirm){ return $m->uninstall($confirm); }));
	}

	if(isset($args['typesense-forget-key'])){
		exit(typesense_run_cli(function($m){ return $m->forget_key(); }, false));
	}

	if(isset($args['typesense-check'])){
		exit(typesense_run_cli(function($m){ return $m->check(); }, false));
	}

	foreach(['upgrade', 'backup'] as $command){
		if(isset($args['typesense-'.$command])){
			exit(typesense_run_cli(function($m) use ($command){ return $m->$command(); }));
		}
	}

	foreach(['start', 'stop', 'restart'] as $command){
		if(isset($args['typesense-'.$command])){
			exit(typesense_run_cli(function($m) use ($command){ return $m->service($command); }));
		}
	}

	// Not one of our commands: let the other plugins handle it
	return $args;
}

function typesense_run_cli($callback, $with_task = true){
	set_time_limit(0);

	$taskID = null;
	if($with_task){
		$taskID = task_get_current();
		if(empty($taskID)){
			$taskID = task_create('typesense', __('The task has been started'));
			task_start($taskID);
		}
	}

	$manager = new Typesense_Manager(function($message, $percent) use ($taskID){
		echo $message."\n";
		if($taskID !== null){
			task_update($taskID, $message, $percent);
		}
	});

	try{
		$message = $callback($manager);
		$code = 0;
	}catch(Throwable $e){
		$message = 'Error: '.$e->getMessage();
		$code = 1;
	}

	echo $message."\n";
	if($taskID !== null){
		task_update($taskID, $message, 100);
	}
	return $code;
}

add_filter('admin_menu', 'typesense_admin_menu', 10, 1);
function typesense_admin_menu($menu){
	global $globals;

	$menu['typesense'] = [
		'name' => 'Typesense',
		'href' => $globals['ind'].'act=typesense',
		'icon' => $globals['panel_url'].'/typesense/images/icon.svg',
		'attr' => 'width=16',
	];
	return $menu;
}

admin_act('typesense', 'typesense_admin');
function typesense_admin(){
	global $typesense_notice, $typesense_token;

	if(!headers_sent()){
		header('Cache-Control: no-store');
	}
	$typesense_token = typesense_csrf_token();
	$typesense_notice = null;
	if(isset($_POST['ts_q'])){
		echo typesense_handle_query(new Typesense_Manager(), $typesense_token);
		exit;
	}
	if(isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST'){
		$typesense_notice = typesense_handle_post($typesense_token);
	}
	theme_for_act('typesense_admin_theme', 'typesense');
}

// Webuzo does not document its CSRF protection, so the plugin brings its own:
// SameSite cookie + hidden field + request origin.
function typesense_csrf_token(){
	$name = 'webuzo_typesense_csrf';
	if(isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) && preg_match('/^[0-9a-f]{64}$/D', $_COOKIE[$name])){
		return $_COOKIE[$name];
	}
	$token = bin2hex(random_bytes(32));
	$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? '; Secure' : '';
	header('Set-Cookie: '.$name.'='.$token.'; Path=/; HttpOnly; SameSite=Strict'.$secure, false);
	return $token;
}

function typesense_same_origin(){
	if(isset($_SERVER['HTTP_SEC_FETCH_SITE'])){
		return $_SERVER['HTTP_SEC_FETCH_SITE'] === 'same-origin';
	}
	if(empty($_SERVER['HTTP_ORIGIN']) || empty($_SERVER['HTTP_HOST'])){
		return false;
	}
	return (string) preg_replace('#^https?://#i', '', $_SERVER['HTTP_ORIGIN']) === $_SERVER['HTTP_HOST'];
}

function typesense_verified($token){
	$sent = isset($_POST['ts_token']) && is_string($_POST['ts_token']) ? $_POST['ts_token'] : '';
	return isset($_COOKIE['webuzo_typesense_csrf']) && hash_equals($token, $sent) && typesense_same_origin();
}

function typesense_handle_query($manager, $token){
	if(!typesense_verified($token)){
		$html = '<p class="tsp-fault" role="alert">'.typesense_t('The request could not be verified. Reload the page.').'</p>';
	}else{
		$op = isset($manager->state()['operation']) ? $manager->state()['operation'] : null;
		$html = typesense_view($manager, (array) $_POST['ts_q'], typesense_is_busy($op));
	}
	return '<div id="tsp-fragment">'.$html.'</div>';
}

function typesense_handle_post($token){
	if(!typesense_verified($token)){
		return ['error', typesense_t('The request could not be verified. Reload the page and try again.')];
	}

	$action = isset($_POST['ts_action']) ? $_POST['ts_action'] : '';

	if($action === 'restore' || $action === 'delete-backup'){
		$id = isset($_POST['ts_backup']) ? $_POST['ts_backup'] : '';
		if(!Typesense_Manager::valid_backup_id($id)){
			return ['error', typesense_t('That backup is not valid.')];
		}
		typesense_bg($action, $id);
	}elseif($action === 'create-key'){
		$input = [];
		foreach(['description', 'collections', 'access', 'days'] as $name){
			$input[$name] = isset($_POST['ts_'.$name]) && is_string($_POST['ts_'.$name]) ? $_POST['ts_'.$name] : '';
		}
		try{
			Typesense_Manager::key_spec($input);
		}catch(InvalidArgumentException $e){
			return ['error', $e->getMessage()];
		}
		typesense_bg('create-key', typesense_encode_args($input));
	}elseif($action === 'data'){
		$input = isset($_POST['ts_d']) && is_array($_POST['ts_d']) ? $_POST['ts_d'] : [];
		try{
			Typesense_Manager::data_spec($input);
		}catch(InvalidArgumentException $e){
			return ['error', $e->getMessage()];
		}
		typesense_bg('data', typesense_encode_args($input));
	}elseif($action === 'memory'){
		$input = [
			'guard' => isset($_POST['ts_guard']) ? $_POST['ts_guard'] : '0',
			'limit' => isset($_POST['ts_limit']) ? $_POST['ts_limit'] : '',
		];
		try{
			Typesense_Manager::memory_spec($input);
		}catch(InvalidArgumentException $e){
			return ['error', $e->getMessage()];
		}
		typesense_bg('memory', typesense_encode_args($input));
	}elseif($action === 'delete-key'){
		$id = isset($_POST['ts_backup']) && is_string($_POST['ts_backup']) ? $_POST['ts_backup'] : '';
		if(!preg_match('/^\d{1,9}$/D', $id)){
			return ['error', typesense_t('That key is not valid.')];
		}
		typesense_bg('delete-key', $id);
	}elseif($action === 'uninstall'){
		$word = isset($_POST['ts_confirm']) && is_string($_POST['ts_confirm']) ? strtolower(trim($_POST['ts_confirm'])) : '';
		if($word !== Typesense_Manager::UNINSTALL_WORD){
			return ['error', typesense_t('Type “%s” to confirm.', Typesense_Manager::UNINSTALL_WORD)];
		}
		typesense_bg('uninstall', $word);
	}elseif(in_array($action, ['forget-key', 'install', 'upgrade', 'backup', 'start', 'stop', 'restart', 'check'], true)){
		typesense_bg($action);
	}else{
		return ['error', typesense_t('Invalid action.')];
	}
	return ['ok', typesense_t('Request sent. The result will appear here in a few seconds.')];
}

function typesense_admin_theme(){
	$manager = new Typesense_Manager();
	$state = $manager->state();
	$state['new_key_value'] = $manager->new_key($state);
	typesense_render($state);
}
