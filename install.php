<?php

if(PHP_SAPI !== 'cli' || !function_exists('typesense_run_cli')){
	exit(1);
}

global $globals;

$ts_web = $globals['web_admin'].'/typesense';
if(!is_dir($ts_web)){
	mkdir($ts_web, 0755);
}
if(!file_exists($ts_web.'/images')){
	symlink(__DIR__.'/images', $ts_web.'/images');
}

exit(typesense_run_cli(function($manager){
	return $manager->install();
}));
