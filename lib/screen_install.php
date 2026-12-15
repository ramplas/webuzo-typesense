<?php

function typesense_logo(){
	return '<svg class="tsp-logo" viewBox="0 0 64 64" aria-hidden="true"><rect width="64" height="64" rx="14" fill="#0472ed"/><circle cx="28" cy="28" r="13" fill="none" stroke="#fff" stroke-width="6"/><path d="M38 38l13 13" stroke="#ffe27a" stroke-width="7" stroke-linecap="round"/></svg>';
}

function typesense_split($left, $right){
	return '<div class="tsp-split"><section>'.$left.'</section><section>'.$right.'</section></div>';
}

function typesense_install_steps($percent){
	$steps = [10 => typesense_t('User and folders'), 20 => typesense_t('Latest stable version'), 30 => typesense_t('Download'), 50 => typesense_t('Program check'), 75 => typesense_t('Service setup'), 90 => typesense_t('Startup')];
	$current = 10;
	foreach($steps as $at => $label){
		if($percent >= $at){
			$current = $at;
		}
	}
	$html = '<ol class="tsp-progress">';
	foreach($steps as $at => $label){
		$html .= '<li'.($at < $current ? ' data-state="done"' : ($at === $current ? ' data-state="now" aria-current="step"' : '')).'><span>'.$label.'</span>'.($at < $current ? '<span class="tsp-sr"> ('.typesense_t('done').')</span>' : '').'</li>';
	}
	return $html.'</ol>';
}

function typesense_render_installing($op){
	$left = typesense_logo().'<h2 id="tsp-title" tabindex="-1">'.typesense_t('Installing Typesense').'</h2>';
	$left .= '<p><strong class="tsp-now">'.($op ? typesense_e(typesense_op_message($op)) : typesense_t('Request sent.').' '.typesense_t('Waiting for the server…')).'</strong></p>';
	$left .= '<p>'.typesense_t('You can leave this page.').'</p>';
	$percent = $op && isset($op['percent']) ? (int) $op['percent'] : 0;
	$left .= '<div class="tsp-meter"><progress aria-label="'.typesense_t('Progress').'"'.($op ? ' max="100" value="'.$percent.'"' : '').'></progress>'.($op ? '<span>'.$percent.' %</span>' : '').'</div>';
	return typesense_split($left, '<h3>'.typesense_t('Steps').'</h3>'.typesense_install_steps($percent));
}

function typesense_render_absent(array $s, $busy, $sent){
	global $typesense_notice;

	$op = $s['operation'];
	$action = isset($_POST['ts_action']) ? $_POST['ts_action'] : '';
	if($busy ? $op['name'] === 'install' : ($sent && $action === 'install')){
		return typesense_render_installing($busy ? $op : null);
	}

	$off = $busy || $sent;
	$html = typesense_operation($op, $busy, $typesense_notice);
	if($op && $op['name'] === 'uninstall' && $op['status'] !== 'ok'){
		return $html.'<section class="tsp-alone"><h2 id="tsp-title" tabindex="-1" class="tsp-heading">'.typesense_t('Delete Typesense and all its data').'</h2>'.typesense_uninstall_form(count($s['backups']), $off).'</section>';
	}

	$left = typesense_logo().'<h2 id="tsp-title" tabindex="-1">'.typesense_t('Install Typesense').'</h2>';
	$left .= '<p>'.typesense_t('Latest stable version, reachable only from this server.').'</p>';
	$left .= typesense_button('install', typesense_t('Install'), 'tsp-btn-primary tsp-btn-large', [], $off);
	$right = '<h3>'.typesense_t('Requirements').'</h3><ul class="tsp-needs">';
	foreach([
		typesense_t('Webuzo %s or later', Typesense_Manager::MIN_WEBUZO),
		typesense_t('1 GB free in /opt'),
		typesense_t('Ports 8107 and 8108 unused'),
		typesense_t('Enough RAM for the whole index'),
	] as $need){
		$right .= '<li>'.$need.'</li>';
	}
	$html .= typesense_split($left, $right.'</ul>');
	$html .= '<details class="tsp-remove"><summary>'.typesense_t('Remove the plugin from Webuzo').'</summary>'.typesense_remove_steps().'</details>';
	if($op || $typesense_notice){
		return $html;
	}

	// Uninstalling also deletes the state, so the server cannot tell "just deleted" from
	// "never installed": assets/admin.js remembers it and shows this template.
	$left = '<span class="tsp-done" aria-hidden="true"></span><h2 id="tsp-title" tabindex="-1">'.typesense_t('Typesense has been deleted').'</h2>';
	$left .= '<p>'.typesense_t('Now remove the plugin from Webuzo.').'</p>';
	$left .= typesense_button('install', typesense_t('Install again'), '', [], false);
	return $html.'<template id="tsp-removed">'.typesense_split($left, '<h3>'.typesense_t('Remove the plugin from Webuzo').'</h3>'.typesense_remove_steps()).'</template>';
}
