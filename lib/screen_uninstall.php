<?php

function typesense_uninstall_form($backups, $off){
	global $globals, $typesense_token;

	$word = Typesense_Manager::UNINSTALL_WORD;
	$html = '<ul class="tsp-gone">';
	foreach([
		typesense_t('Collections and synonyms'),
		$backups ? typesense_plural($backups, typesense_t('backup'), typesense_t('backups')) : '',
		typesense_t('All keys'),
		typesense_t('The program and its service'),
	] as $item){
		$html .= $item === '' ? '' : '<li>'.$item.'</li>';
	}
	$html .= '</ul>';

	$html .= '<form class="tsp-form tsp-danger" method="post" autocomplete="off" action="'.typesense_e($globals['ind'].'act=typesense').'">';
	$html .= '<input type="hidden" name="ts_token" value="'.typesense_e($typesense_token).'"><input type="hidden" name="ts_action" value="uninstall">';
	$html .= '<div class="tsp-danger-text"><strong>'.typesense_t('This cannot be undone').'</strong>'.($backups ? '<p>'.typesense_t('To keep the backups, copy %s first.', '<code>/var/backups/typesense</code>').'</p>' : '').'</div>';
	$html .= '<div class="tsp-field"><label for="tsp-confirm">'.typesense_t('Type “%s” to confirm', $word).'</label>';
	$html .= '<input type="text" id="tsp-confirm" name="ts_confirm" required pattern="\\s*[Tt][Yy][Pp][Ee][Ss][Ee][Nn][Ss][Ee]\\s*" title="'.$word.'" maxlength="40" spellcheck="false" autocapitalize="none" autocorrect="off"></div>';
	return $html.'<button type="submit" id="tsp-do-uninstall" class="tsp-btn tsp-btn-danger"'.($off ? ' disabled' : '').'>'.typesense_t('Delete everything').'</button></form>';
}

// Webuzo only documents activating and deactivating, and deleting the folder of an active plugin
// could stop the panel from loading: that is why this step is not automated.
function typesense_remove_steps(){
	$html = '<ol class="tsp-steps"><li>'.typesense_t('Deactivate Typesense in <strong>Plugins > Installed Plugins</strong>.').'</li>';
	$html .= '<li>'.typesense_t('Delete it there. If Webuzo has no such option, run this as root:');
	return $html.'<dl class="tsp-conn">'.typesense_copy_row(typesense_t('Delete the plugin folder'), 'rm -rf '.escapeshellarg(dirname(__DIR__))).'</dl></li></ol>';
}

function typesense_uninstall_panel($backups, $off){
	$html = '<section class="tsp-section"><h3 class="tsp-sr">'.typesense_t('Uninstall').'</h3><div class="tsp-card"><div class="tsp-head"><h4>1. '.typesense_t('Delete Typesense and all its data').'</h4></div><div class="tsp-body">';
	$html .= '<p class="tsp-note">'.typesense_t('Searches in your applications will fail immediately.').'</p>'.typesense_uninstall_form($backups, $off);
	return $html.'</div></div>'.typesense_card('<div class="tsp-head"><h4>2. '.typesense_t('Remove the plugin from Webuzo').'</h4></div><div class="tsp-body">'.typesense_remove_steps().'</div>').'</section>';
}
