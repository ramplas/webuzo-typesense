<?php

function typesense_e($value){
	return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function typesense_iso($timestamp){
	return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
}

function typesense_time($timestamp, $as = 'full', $class = ''){
	return '<time data-as="'.$as.'"'.($class === '' ? '' : ' class="'.$class.'"').' datetime="'.typesense_iso($timestamp).'">'
		.gmdate($as === 'clock' ? 'H:i:s' : 'Y-m-d H:i', $timestamp).' UTC</time>';
}

function typesense_button($action, $label, $class, array $confirm, $disabled, $backup = ''){
	global $globals, $typesense_token;

	$html = '<form class="tsp-form" method="post" action="'.typesense_e($globals['ind'].'act=typesense').'"';
	foreach($confirm as $name => $value){
		$html .= ' data-'.$name.'="'.typesense_e($value).'"';
	}
	$html .= '><input type="hidden" name="ts_token" value="'.typesense_e($typesense_token).'">';
	$html .= '<input type="hidden" name="ts_action" value="'.typesense_e($action).'">';
	if(is_array($backup)){
		foreach($backup as $name => $value){
			$html .= '<input type="hidden" name="ts_d['.$name.']" value="'.typesense_e($value).'">';
		}
		$backup = substr(md5(json_encode($backup)), 0, 10);
	}elseif($backup !== ''){
		$html .= '<input type="hidden" name="ts_backup" value="'.typesense_e($backup).'">';
	}
	$id = 'tsp-do-'.$action.($backup === '' ? '' : '-'.$backup);
	return $html.'<button type="submit" id="'.typesense_e($id).'" class="tsp-btn '.$class.'"'.($disabled ? ' disabled' : '').'>'.typesense_e($label).'</button></form>';
}

function typesense_copy_row($label, $value){
	return '<div><dt>'.typesense_e($label).'</dt><dd><div class="tsp-copy"><code>'.typesense_e($value).'</code>'
		.'<button type="button" class="tsp-btn tsp-btn-small tsp-i-copy" data-copy="'.typesense_e($value).'">'.typesense_t('Copy').'</button></div></dd></div>';
}

function typesense_heading($title, $note = '', $side = ''){
	return '<div class="tsp-head"><div><h3>'.$title.'</h3>'.($note === '' ? '' : '<p class="tsp-note">'.$note.'</p>').'</div>'.$side.'</div>';
}

function typesense_card($body, $class = ''){
	return '<div class="tsp-card'.($class === '' ? '' : ' '.$class).'">'.$body.'</div>';
}

function typesense_chip($text, $tone = ''){
	return '<span class="tsp-chip"'.($tone === '' ? '' : ' data-tone="'.$tone.'"').'>'.typesense_e($text).'</span>';
}

function typesense_toggle($id, $label, $open){
	return '<button type="button" class="tsp-btn tsp-btn-primary tsp-i-plus" data-toggle="'.$id.'" aria-controls="'.$id.'" aria-expanded="'.($open ? 'true' : 'false').'" data-label="'.$label.'">'.($open ? typesense_t('Cancel') : $label).'</button>';
}

function typesense_drawer($id, $form, $open){
	return '<div class="tsp-create" id="'.$id.'"'.($open ? '' : ' hidden').'>'.$form.'</div>';
}

function typesense_log_line($line){
	$time = null;
	$level = 'I';
	$text = $line;
	if(preg_match('/^(\d{4}-\d\d-\d\dT\S+) \S+ [^:]+: (.*)$/s', $line, $m)){
		$time = strtotime($m[1]);
		$text = $m[2];
	}
	if(preg_match('/^([IWEF])\d{8} [\d:.]+\s+\d+ \S+?\] ?(.*)$/s', $text, $m)){
		$level = $m[1] === 'F' ? 'E' : $m[1];
		$text = $m[2];
	}
	$names = ['I' => typesense_t('Info'), 'W' => typesense_t('Warning'), 'E' => typesense_t('Error')];
	return '<li data-level="'.$level.'">'.($time ? typesense_time($time, 'clock') : '<span></span>')
		.'<span class="tsp-level">'.$names[$level].'</span><span>'.typesense_e($text).'</span></li>';
}

function typesense_op_message(array $op){
	return isset($op['parts']) ? typesense_message($op['parts']) : $op['message'];
}

function typesense_operation($op, $busy, $notice){
	if($notice && $notice[0] === 'error'){
		return '<div class="tsp-op" data-status="error"><strong>'.typesense_t('The action could not be started.').'</strong> '.typesense_e($notice[1]).'</div>';
	}
	if($notice){
		return '<div class="tsp-op" data-status="running"><strong>'.typesense_t('Request sent.').'</strong> '.typesense_t('Waiting for the server…').'<progress aria-label="'.typesense_t('Progress').'"></progress></div>';
	}
	if(!$op){
		return '';
	}
	if($op['status'] === 'running'){
		$html = '<div class="tsp-op" data-status="running"><strong>'.typesense_e(typesense_op_message($op)).'</strong>';
		if(!$busy){
			$html .= typesense_t('. No updates since %s. Check the log.', typesense_time($op['at'], 'ago'));
		}
		return $html.'<progress aria-label="'.typesense_t('Progress').'" max="100" value="'.(isset($op['percent']) ? (int) $op['percent'] : 0).'"></progress></div>';
	}
	if($op['status'] === 'error'){
		return '<div class="tsp-op" data-status="error"><strong>'.typesense_t('The last operation failed').'</strong> '.typesense_time($op['at'], 'ago').'. '.typesense_e(typesense_op_message($op)).'</div>';
	}
	if(time() - $op['at'] > 600){
		return '';
	}
	return '<div class="tsp-op" data-status="ok"><strong>'.typesense_e(typesense_op_message($op)).'</strong>, '.typesense_time($op['at'], 'ago').'</div>';
}

function typesense_is_busy($op){
	return $op && $op['status'] === 'running' && time() - $op['at'] < 600;
}

function typesense_render(array $state){
	global $globals, $typesense_notice, $typesense_token;

	$s = $state + [
		'installed' => false, 'version' => null, 'latest' => null, 'checked_at' => null, 'active' => false,
		'healthy' => false, 'backups' => [], 'logs' => [], 'operation' => null, 'updated_at' => null,
	];
	$op = $s['operation'];
	$busy = typesense_is_busy($op);
	$sent = $typesense_notice && $typesense_notice[0] === 'ok';
	$failed = $typesense_notice ? !$sent : ($op && $op['status'] === 'error');
	$op_key = $op ? $op['status'].$op['at'].$op['message'] : '';

	echo '<style>'.file_get_contents(dirname(__DIR__).'/assets/admin.css').'</style>';
	$lang = typesense_lang();
	$texts = [
		'copy' => typesense_t('Copy'), 'copied' => typesense_t('Copied'), 'cancel' => typesense_t('Cancel'), 'error' => typesense_t('Error'), 'copyFailed' => typesense_t('Could not copy'), 'now' => typesense_t('just now'),
		'expired' => typesense_t('Your panel session expired. Reload the page.'), 'offline' => typesense_t('Could not connect to the panel.'),
		'sendFailed' => typesense_t('The request could not be sent. Check your connection and try again.'),
	];
	echo '<div class="tsp" id="tsp-app" lang="'.$lang.'" data-texts="'.typesense_e(json_encode($texts)).'"><div id="tsp-live" class="tsp-sr" role="status"></div>';
	echo '<div id="tsp-root" data-url="'.typesense_e($globals['ind'].'act=typesense').'" data-busy="'.($busy ? 1 : 0).'" data-sent="'.($sent ? 1 : 0).'" data-failed="'.($failed ? 1 : 0).'" data-token="'.typesense_e($typesense_token).'" data-op="'.typesense_e($op_key).'"><div class="tsp-sheet'.($s['installed'] ? ' tsp-cards' : '').'">';

	if($s['installed']){
		typesense_render_installed($s, $busy, $busy || $sent);
	}else{
		echo typesense_render_absent($s, $busy, $sent);
	}

	echo '</div></div>'.typesense_footer().'</div>';
	echo '<dialog id="tsp-dialog" lang="'.$lang.'" class="tsp-dialog" aria-labelledby="tsp-dialog-title" aria-describedby="tsp-dialog-text"><h1 id="tsp-dialog-title"></h1><p id="tsp-dialog-text"></p>';
	echo '<form method="dialog"><button class="tsp-btn" value="" autofocus>'.typesense_t('Cancel').'</button><button id="tsp-dialog-ok" class="tsp-btn" value="ok"></button></form></dialog>';
	echo '<script>'.file_get_contents(dirname(__DIR__).'/assets/admin.js').'</script>';
}

// To change the author, edit info.json (it is HTML, as in the Webuzo sample)
function typesense_footer(){
	$info = json_decode((string) @file_get_contents(dirname(__DIR__).'/info.json'), true);
	$html = '<footer class="tsp-foot">'.(empty($info['author']) ? '' : '<p>'.typesense_t('Developed by %s', $info['author']).'</p>');
	$html .= '<div class="tsp-langs" role="group" aria-label="'.typesense_t('Language').'">';
	foreach(typesense_langs() as $code => $name){
		$html .= '<button type="button" lang="'.$code.'" data-lang="'.$code.'" aria-pressed="'.($code === typesense_lang() ? 'true' : 'false').'">'.$name.'</button>';
	}
	return $html.'</div></footer>';
}

function typesense_icon($id){
	$paths = [
		'general' => 'M3 11a7 7 0 0 1 14 0M10 11l3-3.5M3 15h14',
		'collections' => 'M3.5 5a6.5 2.5 0 0 0 13 0a6.5 2.5 0 0 0-13 0v10a6.5 2.5 0 0 0 13 0V5M3.5 10a6.5 2.5 0 0 0 13 0',
		'search' => 'M3.5 9a5.5 5.5 0 0 0 11 0a5.5 5.5 0 0 0-11 0M13.2 13.2L17 17',
		'synonyms' => 'M3 7h12l-3-3M17 13H5l3 3',
		'keys' => 'M3 13.5a3.5 3.5 0 0 0 7 0a3.5 3.5 0 0 0-7 0M9 11l7.5-7.5M13.5 6.5L16 9',
		'backups' => 'M3 4h14v4H3zM4.5 8v8h11V8M8 11.5h4',
		'log' => 'M4 5h12M4 10h12M4 15h7',
		'uninstall' => 'M4 6h12M8 6V4h4v2M5.5 6l.8 10.5h7.4L14.5 6',
	];
	return '<svg viewBox="0 0 20 20" aria-hidden="true"><path d="'.$paths[$id].'"/></svg>';
}

function typesense_memory_form($m, $off){
	global $globals, $typesense_token;

	if(!$m){
		return '';
	}
	$limit = $m['limit_mb'] ? (string) round($m['limit_mb'] / 1024, 1) : '';
	$html = '<details class="tsp-card tsp-fold"><summary>'.typesense_t('Memory limits').' <span class="tsp-chips">'
		.($m['guard'] ? typesense_chip(typesense_t('Protection on'), 'good') : typesense_chip(typesense_t('No protection'), 'warn'))
		.typesense_chip($limit === '' ? typesense_t('No maximum') : typesense_t('Maximum %s GB', $limit)).'</span></summary>';
	$html .= '<form class="tsp-form tsp-fields" method="post" autocomplete="off" action="'.typesense_e($globals['ind'].'act=typesense').'"';
	foreach([
		'title' => typesense_t('Change the memory limits?'),
		'text' => typesense_t('If Typesense is running, it restarts: searches stop until the index loads again.'),
		'ok' => typesense_t('Save'),
	] as $name => $value){
		$html .= ' data-'.$name.'="'.typesense_e($value).'"';
	}
	$html .= '><input type="hidden" name="ts_token" value="'.typesense_e($typesense_token).'"><input type="hidden" name="ts_action" value="memory">';
	$html .= '<fieldset class="tsp-field"><legend>'.typesense_t('Protection').'</legend><div class="tsp-options">'
		.typesense_option('checkbox', 'ts_guard', '1', $m['guard'], typesense_t('Reject new data when memory is low'),
			typesense_t('When the server has less than %s MB free. Searching and deleting still work.', $m['reserve_mb'])).'</div></fieldset>';
	$html .= '<div class="tsp-field"><label for="tsp-memory-limit">'.typesense_t('Maximum for Typesense, in GB').'</label><input type="number" id="tsp-memory-limit" name="ts_limit" min="0.5" step="0.1" inputmode="decimal" placeholder="'.typesense_t('No maximum').'" aria-describedby="tsp-memory-limit-note" value="'.$limit.'">'
		.'<p class="tsp-note" id="tsp-memory-limit-note">'.typesense_t('If it reaches it, Linux closes Typesense and searches stop, but MySQL and Webuzo keep running.').'</p></div>';
	return $html.'<div class="tsp-wide"><button type="submit" id="tsp-do-memory" class="tsp-btn tsp-btn-primary"'.($off ? ' disabled' : '').'>'.typesense_t('Save limits').'</button></div></form></details>';
}

function typesense_backup_button($class, $off, $id = 'tsp-do-backup'){
	return str_replace('id="tsp-do-backup"', 'id="'.$id.'"', typesense_button('backup', typesense_t('Create backup'), $class, [
		'title' => typesense_t('Create a backup?'),
		'text' => typesense_t('Searches stop while the data is copied.'),
		'ok' => typesense_t('Create backup'),
	], $off));
}

function typesense_last_backup(array $backups, $off){
	$good = array_filter($backups, function($b){ return strpos($b['label'], 'failed-') !== 0; });
	$last = $good ? typesense_time(max(array_column($good, 'created_at')), 'ago') : typesense_t('No backups yet');
	$total = $backups ? typesense_t('%s in total', typesense_plural(count($backups), typesense_t('backup'), typesense_t('backups'))) : typesense_t('Searches stop while the data is copied.');
	return typesense_card('<div class="tsp-head"><h4>'.typesense_t('Last backup').'</h4></div><div class="tsp-body"><p class="tsp-last">'.$last.'</p><p class="tsp-note">'.$total.'</p><div class="tsp-actions">'
		.typesense_backup_button('tsp-btn-primary', $off, 'tsp-do-backup-now').($backups ? '<button type="button" class="tsp-btn" data-goto="tsp-tab-backups">'.typesense_t('View backups').'</button>' : '').'</div></div>');
}

function typesense_render_installed(array $s, $busy, $off){
	global $typesense_notice;

	$newer = $s['latest'] && version_compare($s['latest'], $s['version'], '>');
	$doing = [
		'install' => typesense_t('Installing Typesense'), 'upgrade' => typesense_t('Updating Typesense'), 'backup' => typesense_t('Creating a backup'),
		'restore' => typesense_t('Restoring a backup'), 'start' => typesense_t('Starting Typesense'), 'stop' => typesense_t('Stopping Typesense'), 'restart' => typesense_t('Restarting Typesense'),
		'uninstall' => typesense_t('Uninstalling Typesense'), 'memory' => typesense_t('Applying the memory limits'),
	];
	if($busy && isset($doing[$s['operation']['name']])){
		$status = ['warn', $doing[$s['operation']['name']], $s['operation']['name'] === 'uninstall' ? typesense_t('Searches no longer work.') : typesense_t('Searches may fail until it finishes.')];
	}elseif($s['healthy']){
		$status = ['ok', typesense_t('Running'), empty($s['rejecting']) ? '' : typesense_t('It rejects new data because the server is low on memory.')];
	}elseif($s['active']){
		$status = ['warn', typesense_t('Not responding yet'), typesense_t('It may be loading the index into memory.')];
	}else{
		$status = ['off', typesense_t('Stopped'), typesense_t('Searches do not work.')];
	}
	$oom = !$busy && !empty($s['oom']);

	// The check runs daily: without the time, the status would look current
	echo '<div class="tsp-card tsp-bar"><header class="tsp-top">'.typesense_logo().'<h2 id="tsp-title" tabindex="-1">Typesense <span class="tsp-status" data-tone="'.$status[0].'">'.$status[1].'</span></h2>';
	echo '<div class="tsp-sub"><p>'.($busy ? typesense_t('Version %s', typesense_e($s['version'])) : typesense_t('Version %s, checked %s', typesense_e($s['version']), typesense_time($s['updated_at'], 'ago'))).'</p>';
	echo typesense_button('check', typesense_t('Check for updates'), 'tsp-btn-link', [], $off).($status[2] === '' ? '' : '<p>'.$status[2].'</p>').'</div><div class="tsp-actions">';
	if($newer){
		echo typesense_button('upgrade', typesense_t('Update to %s', $s['latest']), $s['active'] ? 'tsp-btn-primary' : '', [
			'title' => typesense_t('Update to %s?', $s['latest']),
			'text' => typesense_t('Read the release notes first. Searches stop during the update, and if it fails, %s is restored.', $s['version']),
			'ok' => typesense_t('Update'),
		], $off);
	}
	if($s['active']){
		echo typesense_button('restart', typesense_t('Restart'), 'tsp-i-refresh', [
			'title' => typesense_t('Restart Typesense?'),
			'text' => typesense_t('Searches stop until the index loads again.'),
			'ok' => typesense_t('Restart'),
		], $off);
		echo typesense_button('stop', typesense_t('Stop'), 'tsp-btn-remove tsp-i-stop', [
			'title' => typesense_t('Stop Typesense?'),
			'text' => typesense_t('Searches stop until you start it again. Your data is kept.'),
			'ok' => typesense_t('Stop'),
			'danger' => 1,
		], $off);
	}else{
		echo typesense_button('start', typesense_t('Start'), 'tsp-btn-primary tsp-i-play', [], $off);
	}
	echo '</div></header>';

	$count = count($s['backups']);
	$tabs = [
		'general' => [typesense_t('General'), 0], 'collections' => [typesense_t('Collections'), 0], 'search' => [typesense_t('Search'), 0], 'synonyms' => [typesense_t('Synonyms'), 0],
		'keys' => [typesense_t('Keys'), isset($s['keys']) ? count($s['keys']) : 0], 'backups' => [typesense_t('Backups'), $count], 'log' => [typesense_t('Log'), 0], 'uninstall' => [typesense_t('Uninstall'), 0],
	];
	echo '<div class="tsp-tabs" role="tablist" aria-orientation="horizontal" aria-label="'.typesense_t('Typesense sections').'">';
	foreach($tabs as $id => $tab){
		echo '<button type="button" role="tab" id="tsp-tab-'.$id.'" '.($id === 'general' ? 'aria-selected="true"' : 'aria-selected="false" tabindex="-1"').'>'.typesense_icon($id).'<span class="tsp-tab-label">'.$tab[0].'</span>'.($tab[1] ? ' <span class="tsp-count">'.$tab[1].'</span>' : '').'</button>';
	}
	echo '</div></div><div class="tsp-main">'.typesense_operation($s['operation'], $busy, $typesense_notice);
	if($oom){
		echo '<div class="tsp-op" data-status="error"><strong>'.typesense_t('Linux closed Typesense because it ran out of memory.').'</strong> '
			.(empty($s['memory']['limit_mb']) ? typesense_t('Free up memory or add more before starting it.') : typesense_t('Raise its maximum in General > Memory limits, and then start it.')).'</div>';
	}

	echo '<div role="tabpanel" aria-labelledby="tsp-tab-general"><section class="tsp-section"><h3 class="tsp-sr">'.typesense_t('General').'</h3>';
	echo typesense_view_slot('stats', ['view' => 'stats']).typesense_memory_form(isset($s['memory']) ? $s['memory'] : null, $off);
	echo '<div class="tsp-pair">'.typesense_card('<div class="tsp-head"><h4>'.typesense_t('Connection').'</h4><button type="button" class="tsp-btn tsp-btn-quiet tsp-i-plus" data-goto="tsp-tab-keys">'.typesense_t('Create key').'</button></div><dl class="tsp-conn tsp-body">'
		.typesense_copy_row(typesense_t('Address, only from this server'), 'http://127.0.0.1:'.Typesense_Manager::PORT)
		.typesense_copy_row(typesense_t('View the admin key, over SSH as root'), 'grep API_KEY /etc/typesense/env').'</dl>').typesense_last_backup($s['backups'], $off).'</div></section></div>';

	foreach(['collections' => 'collections', 'search' => 'search', 'synonyms' => 'sets'] as $id => $view){
		echo '<div role="tabpanel" aria-labelledby="tsp-tab-'.$id.'" hidden="until-found"><section class="tsp-section">'.typesense_view_slot($id, ['view' => $view]).'</section></div>';
	}

	typesense_render_keys($s, $off);

	echo '<div role="tabpanel" aria-labelledby="tsp-tab-backups" hidden="until-found"><section class="tsp-section"><div class="tsp-card">';
	echo typesense_heading(typesense_t('Backups'), typesense_t('In %s', '<code>/var/backups/typesense</code>'), typesense_backup_button('tsp-btn-primary tsp-i-plus', $off));
	if(!$s['backups']){
		echo '<p class="tsp-empty">'.typesense_t('No backups yet').'</p>';
	}else{
		$labels = ['manual' => typesense_t('Manual'), 'pre-upgrade' => typesense_t('Before updating'), 'pre-restore' => typesense_t('Before restoring'), 'failed-upgrade' => typesense_t('Failed update'), 'failed-restore' => typesense_t('Failed restore')];
		echo '<table class="tsp-table" aria-label="'.typesense_t('Backups').'"><thead><tr><th scope="col">'.typesense_t('Date').'</th><th scope="col">'.typesense_t('Type').'</th><th scope="col">'.typesense_t('Version').'</th><th scope="col">'.typesense_t('Actions').'</th></tr></thead><tbody>';
		foreach($s['backups'] as $b){
			$failed = strpos($b['label'], 'failed-') === 0;
			echo '<tr><th scope="row">'.typesense_time($b['created_at']).typesense_time($b['created_at'], 'ago', 'tsp-ago').'</th>';
			echo '<td data-label="'.typesense_t('Type').'">'.typesense_chip(isset($labels[$b['label']]) ? $labels[$b['label']] : $b['label'], $failed ? 'bad' : ($b['label'] === 'manual' ? '' : 'info')).'</td>';
			echo '<td data-label="'.typesense_t('Version').'">'.typesense_e($b['version']).'</td><td><div class="tsp-row-actions">';
			if($b['label'] !== 'failed-upgrade'){
				echo typesense_button('restore', typesense_t('Restore'), 'tsp-btn-small', [
					'title' => typesense_t('Restore this backup?'),
					'text' => typesense_t('Data and limited keys go back to {date}. The current state is backed up first.'),
					'ok' => typesense_t('Restore'),
					'time' => typesense_iso($b['created_at']),
				], $off, $b['id']);
			}
			echo typesense_button('delete-backup', typesense_t('Delete'), 'tsp-btn-small tsp-btn-remove', [
				'title' => typesense_t('Delete this backup?'),
				'text' => typesense_t('The backup from {date} cannot be recovered.%s', ($count === 1 ? typesense_t(' It is the only one you have.') : '')),
				'ok' => typesense_t('Delete'),
				'danger' => 1,
				'time' => typesense_iso($b['created_at']),
			], $off, $b['id']);
			echo '</div></td></tr>';
		}
		echo '</tbody></table>';
	}

	echo '</div></section></div><div role="tabpanel" aria-labelledby="tsp-tab-log" hidden="until-found"'.($s['logs'] ? '' : ' tabindex="0"').'><section class="tsp-section"><div class="tsp-card">';
	if($s['logs']){
		echo typesense_heading(typesense_t('Log'), typesense_t('Last %s lines', count($s['logs'])), '<label class="tsp-check"><input type="checkbox" id="tsp-only-alerts"> '.typesense_t('Warnings and errors only').'</label>');
		echo '<ol class="tsp-log" tabindex="0" aria-label="'.typesense_t('Log').'">'.implode('', array_map('typesense_log_line', $s['logs'])).'</ol>';
	}else{
		echo typesense_heading(typesense_t('Log')).'<p class="tsp-empty">'.typesense_t('No entries').'</p>';
	}
	echo '</div></section></div>';

	echo '<div role="tabpanel" aria-labelledby="tsp-tab-uninstall" hidden="until-found">'.typesense_uninstall_panel(count($s['backups']), $off).'</div></div>';
}
