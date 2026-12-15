<?php

function typesense_collections_label(array $collections){
	return implode(', ', array_map(function($name){
		return $name === '*' ? typesense_t('All') : preg_replace('/\.\*$/', '*', $name);
	}, $collections));
}

function typesense_access_label(array $actions){
	sort($actions);
	foreach(Typesense_Manager::KEY_ACTIONS as $access => $known){
		sort($known);
		if($actions === $known){
			return $access === 'search' ? typesense_t('Search only') : typesense_t('Read and write');
		}
	}
	return in_array('*', $actions, true) ? typesense_t('Full control') : implode(', ', $actions);
}

function typesense_render_new_key(array $key, $off){
	$html = '<div class="tsp-card tsp-newkey" data-seconds="'.(int) $key['seconds'].'"><h3>'.typesense_t('Copy the key “%s” now', typesense_e($key['description'])).'</h3>';
	$html .= '<p>'.typesense_t('You cannot see it again. It disappears in %s min.', max(1, (int) ceil($key['seconds'] / 60))).'</p><dl class="tsp-conn">';
	$html .= typesense_copy_row(typesense_t('Key'), $key['value']);
	if($key['access'] === 'write'){
		$env = "SCOUT_DRIVER=typesense\n";
		if(preg_match('/^([A-Za-z0-9_-]+)\.\*$/D', implode(',', $key['collections']), $m)){
			$env .= 'SCOUT_PREFIX='.$m[1]."\n";
		}
		$env .= 'TYPESENSE_HOST=127.0.0.1'."\n".'TYPESENSE_PORT='.Typesense_Manager::PORT."\nTYPESENSE_PROTOCOL=http\nTYPESENSE_API_KEY=".$key['value'];
		$html .= typesense_copy_row(typesense_t('For Laravel Scout (.env)'), $env);
	}
	return $html.'</dl>'.typesense_button('forget-key', typesense_t('I have copied it'), 'tsp-btn-primary', [], $off).'</div>';
}

function typesense_render_key_form(array $s, $off){
	global $globals, $typesense_token;

	$old = function($name, $default){
		return isset($_POST['ts_action'], $_POST[$name]) && $_POST['ts_action'] === 'create-key' && is_string($_POST[$name]) ? $_POST[$name] : $default;
	};
	$access = $old('ts_access', 'write');
	$days = $old('ts_days', '0');
	$names = isset($s['collections']) ? $s['collections'] : [];

	$html = '<form class="tsp-form tsp-fields tsp-key-fields" method="post" autocomplete="off" action="'.typesense_e($globals['ind'].'act=typesense').'">';
	$html .= '<input type="hidden" name="ts_token" value="'.typesense_e($typesense_token).'"><input type="hidden" name="ts_action" value="create-key">';

	$html .= '<div class="tsp-field"><label for="tsp-key-name">'.typesense_t('Name').'</label><input type="text" id="tsp-key-name" name="ts_description" required maxlength="80" value="'.typesense_e($old('ts_description', '')).'"></div>';

	$html .= '<div class="tsp-field"><label for="tsp-key-collections">'.typesense_t('Collections').'</label><input type="text" id="tsp-key-collections" name="ts_collections" required maxlength="500" spellcheck="false" autocapitalize="none" list="tsp-key-list" aria-describedby="tsp-key-collections-note" value="'.typesense_e($old('ts_collections', '')).'">';
	$html .= '<p class="tsp-note" id="tsp-key-collections-note">'.typesense_t('Separated by commas. <code>store_*</code>: all that start that way. <code>*</code>: all.').'</p><datalist id="tsp-key-list">';
	foreach($names as $name){
		$html .= '<option value="'.typesense_e($name).'">';
	}
	$html .= '</datalist></div>';

	$html .= '<div class="tsp-field"><label for="tsp-key-days">'.typesense_t('Expiration').'</label><select id="tsp-key-days" name="ts_days">';
	foreach(['0' => typesense_t('Never expires'), '30' => typesense_t('30 days'), '90' => typesense_t('90 days'), '365' => typesense_t('1 year')] as $value => $text){
		$html .= '<option value="'.$value.'"'.((string) $days === (string) $value ? ' selected' : '').'>'.$text.'</option>';
	}
	$html .= '</select></div>';

	$html .= '<fieldset class="tsp-field tsp-wide"><legend>'.typesense_t('Permission').'</legend><div class="tsp-options">';
	foreach([
		'write' => [typesense_t('Read and write'), typesense_t('For your application\'s server')],
		'search' => [typesense_t('Search only'), typesense_t('The only one that may reach the browser')],
	] as $value => $text){
		$html .= '<label class="tsp-radio"><input type="radio" name="ts_access" value="'.$value.'"'.($access === $value ? ' checked' : '').'><span><strong>'.$text[0].'</strong><br>'.$text[1].'</span></label>';
	}
	$html .= '</div></fieldset>';

	$html .= '<div><button type="submit" id="tsp-do-create-key" class="tsp-btn tsp-btn-primary"'.($off ? ' disabled' : '').'>'.typesense_t('Create key').'</button></div></form>';
	return typesense_card(typesense_heading(typesense_t('Create key'), typesense_t('One per application')).$html);
}

function typesense_render_keys(array $s, $off){
	$keys = isset($s['keys']) ? $s['keys'] : [];

	echo '<div role="tabpanel" aria-labelledby="tsp-tab-keys" hidden="until-found"><section class="tsp-section">';
	if(!empty($s['new_key_value'])){
		echo typesense_render_new_key($s['new_key_value'], $off);
	}
	if($s['healthy']){
		echo typesense_render_key_form($s, $off);
	}
	echo '<div class="tsp-card">'.typesense_heading(typesense_t('Limited keys'), $s['healthy'] ? '' : typesense_t('Start Typesense to create or revoke keys.'));

	if(!$keys){
		echo '<p class="tsp-empty">'.typesense_t('No keys yet').'</p>';
	}else{
		echo '<table class="tsp-table tsp-tall" aria-label="'.typesense_t('Keys').'"><thead><tr><th scope="col">'.typesense_t('Name').'</th><th scope="col">'.typesense_t('Permission').'</th><th scope="col">'.typesense_t('Collections').'</th><th scope="col">'.typesense_t('Expires').'</th><th scope="col">'.typesense_t('Actions').'</th></tr></thead><tbody>';
		foreach($keys as $key){
			$until = $key['expires_at'] ? typesense_time($key['expires_at'], 'ago') : typesense_t('Never');
			$expired = $key['expires_at'] && $key['expires_at'] <= time();
			echo '<tr><th scope="row">'.typesense_e($key['description'] === '' ? typesense_t('Unnamed') : $key['description']).'<span class="tsp-ago">'.typesense_e($key['prefix']).'…'.'</span></th>';
			echo '<td data-label="'.typesense_t('Permission').'">'.typesense_chip(typesense_access_label($key['actions']), $key['actions'] === Typesense_Manager::KEY_ACTIONS['search'] ? '' : 'info').'</td>';
			echo '<td data-label="'.typesense_t('Collections').'">'.typesense_e(typesense_collections_label($key['collections'])).'</td>';
			echo '<td data-label="'.typesense_t('Expires').'">'.($expired ? '<span class="tsp-chip" data-tone="bad">'.typesense_t('Expired, %s', $until).'</span>' : $until).'</td><td>';
			echo typesense_button('delete-key', typesense_t('Revoke'), 'tsp-btn-small tsp-btn-remove', [
				'title' => typesense_t('Revoke this key?'),
				'text' => typesense_t('Applications using “%s” lose access immediately. This cannot be undone.', $key['description']),
				'ok' => typesense_t('Revoke'),
				'danger' => 1,
			], $off || !$s['healthy'], (string) $key['id']);
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
	echo '</div></section></div>';
}
