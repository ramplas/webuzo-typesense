<?php

function typesense_view_slot($id, array $params){
	return '<div class="tsp-view" id="tsp-view-'.$id.'" data-view="'.typesense_e(json_encode($params)).'"><p class="tsp-note">'.typesense_t('Loading…').'</p></div>';
}

function typesense_view(Typesense_Manager $manager, array $in, $off){
	$view = isset($in['view']) && is_string($in['view']) ? $in['view'] : '';
	$views = [
		'stats' => 'typesense_view_stats', 'collections' => 'typesense_view_collections', 'collection' => 'typesense_view_collection',
		'search' => 'typesense_view_search', 'results' => 'typesense_view_results', 'sets' => 'typesense_view_sets', 'set' => 'typesense_view_set',
	];
	try{
		if(!isset($views[$view])){
			throw new InvalidArgumentException(typesense_t('That screen does not exist.'));
		}
		return call_user_func($views[$view], $manager, $in, $off);
	}catch(Throwable $e){
		$back = ['collection' => ['collections', typesense_t('Collections')], 'set' => ['sets', typesense_t('Synonyms')]];
		return (isset($back[$view]) ? typesense_link($back[$view][1], ['view' => $back[$view][0]], 'tsp-back') : '')
			.'<p class="tsp-fault" role="alert">'.typesense_e($e->getMessage()).'</p>';
	}
}

function typesense_link($label, array $params, $class = 'tsp-link', $tab = ''){
	return '<button type="button" class="'.$class.'" data-open="'.typesense_e(json_encode($params)).'"'.($tab === '' ? '' : ' data-tab="'.$tab.'"').'>'.typesense_e($label).'</button>';
}

function typesense_number($n, $decimals = 0){
	return number_format((float) $n, $decimals, '.', ',');
}

function typesense_plural($n, $one, $many){
	return typesense_number($n).' '.($n == 1 ? $one : $many);
}

function typesense_data_form(array $hidden, $body, $after = null){
	global $globals, $typesense_token;

	$html = '<form class="tsp-form tsp-fields" method="post" autocomplete="off" action="'.typesense_e($globals['ind'].'act=typesense').'"'
		.($after ? ' data-after="'.typesense_e(json_encode($after)).'"' : '').'>';
	$html .= '<input type="hidden" name="ts_token" value="'.typesense_e($typesense_token).'"><input type="hidden" name="ts_action" value="data">';
	foreach($hidden as $name => $value){
		$html .= '<input type="hidden" name="ts_d['.$name.']" value="'.typesense_e($value).'">';
	}
	return $html.$body.'</form>';
}

function typesense_input($id, $name, $label, $value, $note = '', $attrs = ''){
	return '<div class="tsp-field"><label for="'.$id.'">'.$label.'</label><input type="text" id="'.$id.'" name="'.$name.'" value="'.typesense_e($value).'" spellcheck="false" autocapitalize="none" autocorrect="off"'
		.($note === '' ? '' : ' aria-describedby="'.$id.'-note"').' '.$attrs.'>'.($note === '' ? '' : '<p class="tsp-note" id="'.$id.'-note">'.$note.'</p>').'</div>';
}

function typesense_option($type, $name, $value, $checked, $label, $note = ''){
	return '<label class="tsp-radio"><input type="'.$type.'" name="'.$name.'" value="'.typesense_e($value).'"'.($checked ? ' checked' : '').'><span><strong>'.typesense_e($label).'</strong>'
		.($note === '' ? '' : '<br>'.$note).'</span></label>';
}

function typesense_tile($icon, $label, $value, $note = ''){
	return '<div data-icon="'.$icon.'" class="tsp-tile"><dt>'.$label.'</dt><dd><span class="tsp-figure">'.$value.'</span>'.($note === '' ? '' : '<span class="tsp-tile-note">'.$note.'</span>').'</dd></div>';
}

function typesense_view_stats($manager, array $in, $off){
	$data = $manager->read_stats();
	$s = $data['stats'];
	$num = function($key) use ($s){ return isset($s[$key]) ? (float) $s[$key] : 0.0; };

	$searches = $num('search_requests_per_second');
	$writes = $num('write_requests_per_second') + $num('import_requests_per_second') + $num('delete_requests_per_second');
	$queued = $num('pending_write_batches');
	$rejected = $num('overloaded_requests_per_second');

	$html = '<h4 class="tsp-sr">'.typesense_t('Content and activity').'</h4><dl class="tsp-tiles">';
	$html .= typesense_tile('documents', typesense_t('Documents'), typesense_number($data['documents']), typesense_plural($data['collections'], typesense_t('collection'), typesense_t('collections')));
	$html .= typesense_tile('searches', typesense_t('Searches per second'), typesense_number($searches, 1), $rejected > 0 ? typesense_t('%s rejected due to overload', typesense_number($rejected, 1)) : '');
	$html .= typesense_tile('time', typesense_t('Search time'), isset($s['search_latency_ms']) ? typesense_number($s['search_latency_ms'], 1).' ms' : '–');
	$html .= typesense_tile('writes', typesense_t('Writes per second'), typesense_number($writes, 1), $queued > 0 ? typesense_plural($queued, typesense_t('batch waiting'), typesense_t('batches waiting')) : '');
	return $html.'</dl>'.typesense_memory_card($data['memory']);
}

function typesense_size($bytes){
	return $bytes < 1073741824 ? typesense_number($bytes / 1048576).' MB' : typesense_number($bytes / 1073741824, 1).' GB';
}

function typesense_usage($label, $used, $max, $note, $warn){
	return '<div><div class="tsp-usage-top"><span>'.$label.'</span><strong>'.typesense_t('%s of %s', typesense_size($used), typesense_size($max)).'</strong></div>'
		.'<progress aria-label="'.$label.'" max="100" value="'.min(100, round($used / $max * 100)).'"'.($warn ? ' data-tone="bad"' : '').'></progress>'
		.'<p class="tsp-note"'.($warn ? ' data-tone="bad"' : '').'>'.$note.'</p></div>';
}

function typesense_memory_card($m){
	$html = '<div class="tsp-head"><h4>'.typesense_t('Memory').'</h4></div>';
	if(!$m){
		return typesense_card($html.'<p class="tsp-note tsp-body">'.typesense_t('The panel cannot read the memory yet. Press “Check for updates”.').'</p>');
	}
	$free = $m['total'] - $m['used'];
	$low = $free < max($m['total'] * .1, min(1073741824, $m['total'] * .25));
	$near = $m['limit'] && $m['typesense'] > $m['limit'] * .85;
	$html .= '<div class="tsp-usage tsp-body">'.typesense_usage(typesense_t('Whole server'), $m['used'], $m['total'], $low
		? typesense_t('Only %s free. Free up memory or add more before importing data.', typesense_size($free)) : typesense_t('%s free', typesense_size($free)), $low);
	$html .= typesense_usage('Typesense', $m['typesense'], $m['limit'] ?: $m['total'], $near
		? typesense_t('Close to its maximum. If it reaches it, searches stop.') : ($m['limit'] ? typesense_t('Of its maximum') : typesense_t('No maximum set')), $near);
	return typesense_card($html.'</div>');
}

function typesense_delete_collection_button(array $c, $off){
	return typesense_button('data', typesense_t('Delete'), 'tsp-btn-small tsp-btn-remove', [
		'title' => typesense_t('Delete “%s”?', $c['name']),
		'text' => typesense_t('This deletes %s, and searches here will fail. You can only recover them from a backup or by importing them again.', typesense_plural($c['num_documents'], typesense_t('document'), typesense_t('documents'))),
		'ok' => typesense_t('Delete collection'),
		'danger' => 1,
		'after' => json_encode(['view' => 'collections']),
	], $off, ['op' => 'delete-collection', 'name' => $c['name']]);
}

function typesense_view_collections($manager, array $in, $off){
	$list = $manager->read_collections();

	$price = typesense_t('price');
	$example = "{\n  \"name\": \"".typesense_t('store_products')."\",\n  \"fields\": [\n    {\"name\": \"".typesense_t('name')."\", \"type\": \"string\"},\n    {\"name\": \"".typesense_t('category')."\", \"type\": \"string\", \"facet\": true},\n    {\"name\": \"$price\", \"type\": \"float\"}\n  ],\n  \"default_sorting_field\": \"$price\"\n}";
	$html = typesense_heading(typesense_t('Collections'), '', typesense_toggle('tsp-new-collection', typesense_t('Create collection'), false));
	$html .= typesense_drawer('tsp-new-collection', typesense_data_form(['op' => 'create-collection'],
		'<div class="tsp-field tsp-wide"><label for="tsp-schema">'.typesense_t('Schema as JSON').'</label><textarea id="tsp-schema" name="ts_d[schema]" rows="12" required spellcheck="false" autocapitalize="none">'."\n".typesense_e($example).'</textarea></div>'
		.'<div><button type="submit" class="tsp-btn tsp-btn-primary"'.($off ? ' disabled' : '').'>'.typesense_t('Create collection').'</button></div>'), false);

	if(!$list){
		return typesense_card($html.'<p class="tsp-empty">'.typesense_t('No collections yet. Laravel Scout creates them when it imports a model.').'</p>');
	}
	$html .= '<table class="tsp-table tsp-tall" aria-label="'.typesense_t('Collections').'"><thead><tr><th scope="col">'.typesense_t('Name').'</th><th scope="col">'.typesense_t('Documents').'</th><th scope="col">'.typesense_t('Synonyms').'</th><th scope="col">'.typesense_t('Created').'</th><th scope="col">'.typesense_t('Actions').'</th></tr></thead><tbody>';
	foreach($list as $c){
		$html .= '<tr><th scope="row">'.typesense_link($c['name'], ['view' => 'collection', 'name' => $c['name']]).'</th>';
		$html .= '<td data-label="'.typesense_t('Documents').'">'.typesense_number($c['num_documents']).'</td>';
		$html .= '<td data-label="'.typesense_t('Synonyms').'">'.(empty($c['synonym_sets']) ? '–' : typesense_e(implode(', ', $c['synonym_sets']))).'</td>';
		$html .= '<td data-label="'.typesense_t('Created').'">'.typesense_time($c['created_at'], 'ago').'</td><td><div class="tsp-row-actions">';
		$html .= typesense_link(typesense_t('Search'), ['view' => 'search', 'name' => $c['name']], 'tsp-btn tsp-btn-small', 'tsp-tab-search');
		$html .= typesense_delete_collection_button($c, $off).'</div></td></tr>';
	}
	return typesense_card($html.'</tbody></table>');
}

function typesense_field_traits(array $f){
	$traits = [];
	foreach(['facet' => typesense_t('Value filters'), 'sort' => typesense_t('Sortable'), 'optional' => typesense_t('Optional'), 'infix' => typesense_t('Inside words'), 'stem' => typesense_t('By word stem')] as $key => $label){
		if(!empty($f[$key])){
			$traits[] = $label;
		}
	}
	if(isset($f['index']) && !$f['index']){
		$traits[] = typesense_t('Not indexed');
	}
	if(isset($f['embed'])){
		$traits[] = typesense_t('Automatic vector');
	}
	if(isset($f['reference'])){
		$traits[] = typesense_t('References %s', $f['reference']);
	}
	return $traits ? '<span class="tsp-chips">'.implode(' ', array_map('typesense_chip', $traits)).'</span>' : '–';
}

function typesense_view_collection($manager, array $in, $off){
	$c = $manager->read_collection($in);
	$here = ['view' => 'collection', 'name' => $c['name']];
	$edit = isset($in['field']) && is_string($in['field']) ? $in['field'] : '';
	$current = null;

	$html = typesense_link(typesense_t('Collections'), ['view' => 'collections'], 'tsp-back');
	$html .= '<div class="tsp-card"><div class="tsp-head"><div><h3 tabindex="-1">'.typesense_e($c['name']).'</h3><p class="tsp-note">'.typesense_plural($c['num_documents'], typesense_t('document'), typesense_t('documents'))
		.(empty($c['default_sorting_field']) ? '' : typesense_t(', sorted by %s', typesense_e($c['default_sorting_field']))).'</p></div><div class="tsp-row-actions">';
	$html .= typesense_link(typesense_t('Search'), ['view' => 'search', 'name' => $c['name']], 'tsp-btn tsp-btn-small', 'tsp-tab-search').typesense_delete_collection_button($c, $off).'</div></div>';

	$html .= '<table class="tsp-table" aria-label="'.typesense_t('Fields').'"><thead><tr><th scope="col">'.typesense_t('Field').'</th><th scope="col">'.typesense_t('Type').'</th><th scope="col">'.typesense_t('Options').'</th><th scope="col">'.typesense_t('Actions').'</th></tr></thead><tbody>';
	foreach($c['fields'] as $f){
		if($f['name'] === $edit){
			$current = $f;
		}
		$html .= '<tr><th scope="row">'.typesense_e($f['name']).'</th><td data-label="'.typesense_t('Type').'"><code>'.typesense_e($f['type']).'</code></td><td data-label="'.typesense_t('Options').'">'.typesense_field_traits($f).'</td><td><div class="tsp-row-actions">';
		if(!isset($f['embed']) && !isset($f['reference']) && in_array($f['type'], Typesense_Manager::field_types(), true)){
			$html .= typesense_link(typesense_t('Edit'), $here + ['field' => $f['name']], 'tsp-btn tsp-btn-small');
		}
		$html .= typesense_button('data', typesense_t('Remove'), 'tsp-btn-small tsp-btn-remove', [
			'title' => typesense_t('Remove the field “%s”?', $f['name']),
			'text' => typesense_t('Queries that use it will fail. Writes wait until this finishes.'),
			'ok' => typesense_t('Remove field'),
			'danger' => 1,
			'after' => json_encode($here),
		], $off, ['op' => 'drop-field', 'collection' => $c['name'], 'name' => $f['name']]).'</div></td></tr>';
	}
	$html .= '</tbody></table></div>';

	$f = $current ?: ['name' => '', 'type' => 'string', 'optional' => true];
	$html .= '<details class="tsp-card tsp-fold" open'.($current ? ' data-focus' : '').'><summary>'.($current ? typesense_t('Edit “%s”', typesense_e($f['name'])) : typesense_t('Add field')).'</summary>';
	$body = $current ? '' : typesense_input('tsp-field-name', 'ts_d[name]', typesense_t('Name'), '', '', 'required maxlength="300"');
	$body .= '<div class="tsp-field"><label for="tsp-field-type">'.typesense_t('Type').'</label><select id="tsp-field-type" name="ts_d[type]">';
	foreach(Typesense_Manager::field_types() as $type){
		$body .= '<option'.($type === $f['type'] ? ' selected' : '').'>'.$type.'</option>';
	}
	$body .= '</select></div><fieldset class="tsp-field tsp-wide"><legend>'.typesense_t('Options').'</legend><div class="tsp-options">';
	foreach([
		'optional' => [typesense_t('Optional'), typesense_t('Needed if some documents lack it')],
		'facet' => [typesense_t('Value filters'), typesense_t('Counts, as in “Category (12)”')],
		'sort' => [typesense_t('Sortable'), typesense_t('New number fields always are')],
		'infix' => [typesense_t('Inside words'), typesense_t('“123” finds “ABC123”. Uses more memory')],
		'stem' => [typesense_t('By word stem'), typesense_t('“run” finds “running”. Other languages need <code>locale</code>')],
	] as $name => $text){
		$body .= typesense_option('checkbox', 'ts_d['.$name.']', '1', !empty($f[$name]), $text[0], $text[1]);
	}
	$body .= '</div></fieldset><div class="tsp-wide"><p class="tsp-note tsp-gap">'.typesense_t('Writes wait until this finishes. With Laravel Scout, also change <code>config/scout.php</code>.').'</p>';
	$body .= '<div class="tsp-actions"><button type="submit" class="tsp-btn tsp-btn-primary"'.($off ? ' disabled' : '').'>'.($current ? typesense_t('Save field') : typesense_t('Add field')).'</button>';
	$body .= ($current ? typesense_link(typesense_t('Cancel'), $here, 'tsp-btn') : '').'</div></div>';
	$html .= typesense_data_form(['op' => 'save-field', 'collection' => $c['name']] + ($current ? ['name' => $f['name']] : []), $body, $here).'</details>';

	$schema = array_diff_key($c, ['num_documents' => 1, 'created_at' => 1]);
	return $html.'<details class="tsp-card tsp-fold"><summary>'.typesense_t('Schema as JSON').'</summary><dl class="tsp-conn tsp-json tsp-body">'
		.typesense_copy_row(typesense_t('Full schema'), json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)).'</dl></details>';
}

function typesense_view_search($manager, array $in, $off){
	$list = $manager->read_collections();
	$html = typesense_heading(typesense_t('Search'));
	if(!$list){
		return typesense_card($html.'<p class="tsp-empty">'.typesense_t('No collections yet').'</p>');
	}
	$selected = isset($in['name']) && is_string($in['name']) ? $in['name'] : '';

	$html .= '<search><form class="tsp-query tsp-body" autocomplete="off"><input type="hidden" name="ts_q[view]" value="results"><input type="hidden" name="ts_q[page]" value="1">';
	$html .= '<div class="tsp-query-main"><div class="tsp-field"><label for="tsp-q-collection">'.typesense_t('Collection').'</label><select id="tsp-q-collection" name="ts_q[name]">';
	foreach($list as $c){
		$html .= '<option value="'.typesense_e($c['name']).'"'.($c['name'] === $selected ? ' selected' : '').'>'.typesense_e($c['name']).' ('.typesense_number($c['num_documents']).')</option>';
	}
	$html .= '</select></div><div class="tsp-field"><label for="tsp-q">'.typesense_t('Search').'</label><input type="search" id="tsp-q" name="ts_q[q]" maxlength="500" spellcheck="false" autocapitalize="none" autocorrect="off" enterkeyhint="search" placeholder="'.typesense_t('Empty: all documents').'"></div>';
	$html .= '<button type="submit" class="tsp-btn tsp-btn-primary tsp-i-search">'.typesense_t('Search').'</button></div>';
	$html .= '<details class="tsp-more"><summary>'.typesense_t('More options').'</summary><div class="tsp-fields">';
	$html .= typesense_input('tsp-q-by', 'ts_q[query_by]', typesense_t('Search in'), '', typesense_t('Empty: all text fields'), 'maxlength="2000"');
	$html .= typesense_input('tsp-q-filter', 'ts_q[filter_by]', typesense_t('Filter'), '', typesense_t('Example: <code>price:&lt;100 &amp;&amp; category:=Clothing</code>'), 'maxlength="2000"');
	$html .= typesense_input('tsp-q-sort', 'ts_q[sort_by]', typesense_t('Sort order'), '', typesense_t('Example: <code>price:asc</code>'), 'maxlength="500"');
	return typesense_card($html.'</div></details></form></search>').'<div id="tsp-results"></div>';
}

// Document text. Only the <mark> tags added by Typesense are kept
function typesense_snippet($text){
	return str_replace(['&lt;mark&gt;', '&lt;/mark&gt;'], ['<mark>', '</mark>'], typesense_e($text));
}

function typesense_view_results($manager, array $in, $off){
	$r = $manager->read_search($in);
	$found = (int) $r['found'];
	$html = '<div class="tsp-head"><p class="tsp-found" data-announce>'.typesense_t('%s in %s ms', $found ? typesense_plural($found, typesense_t('result'), typesense_t('results')) : typesense_t('No results'), (int) $r['search_time_ms']).'</p></div>';
	if(!$found){
		return typesense_card($html.'<p class="tsp-note tsp-body">'.typesense_t('Try other words or remove the filter.').($r['query_by'] === '' ? '' : typesense_t(' Searched in: %s.', typesense_e($r['query_by']))).'</p>');
	}

	$html .= '<ol class="tsp-hits">';
	foreach($r['hits'] as $hit){
		$doc = $hit['document'];
		$marks = [];
		foreach(isset($hit['highlights']) ? $hit['highlights'] : [] as $h){
			$text = isset($h['snippet']) ? $h['snippet'] : (isset($h['snippets']) ? implode(', ', array_filter($h['snippets'], 'is_string')) : '');
			if($text !== ''){
				$marks[$h['field']] = $text;
			}
		}
		$rows = $marks;
		foreach($doc as $name => $value){
			if(count($rows) >= 5){
				break;
			}
			if($name !== 'id' && !isset($rows[$name]) && is_scalar($value) && $value !== ''){
				$value = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
				$rows[$name] = preg_match('/^.{161}/us', $value) ? preg_replace('/^(.{160}).*$/us', '$1…', $value) : $value;
			}
		}
		$html .= '<li><dl>';
		foreach($rows as $name => $text){
			$html .= '<div><dt>'.typesense_e($name).'</dt><dd>'.(isset($marks[$name]) ? typesense_snippet($text) : typesense_e($text)).'</dd></div>';
		}
		$html .= '</dl><details><summary>'.typesense_t('Document %s', typesense_e($doc['id'])).'</summary><pre tabindex="0">'.typesense_e(json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)).'</pre></details></li>';
	}
	$html .= '</ol>';

	$pages = (int) ceil($found / 10);
	if($pages > 1){
		$page = $r['page'];
		$html .= '<nav class="tsp-pages" aria-label="'.typesense_t('Result pages').'"><button type="button" class="tsp-btn tsp-btn-small" data-page="'.($page - 1).'"'.($page < 2 ? ' disabled' : '').'>'.typesense_t('Previous').'</button>';
		$html .= '<span>'.typesense_t('Page %s of %s', typesense_number($page), typesense_number($pages)).'</span><button type="button" class="tsp-btn tsp-btn-small" data-page="'.($page + 1).'"'.($page >= min($pages, 1000) ? ' disabled' : '').'>'.typesense_t('Next').'</button></nav>';
	}
	return typesense_card($html);
}

function typesense_set_users(array $collections, $set){
	return array_values(array_filter($collections, function($c) use ($set){ return isset($c['synonym_sets']) && in_array($set, $c['synonym_sets'], true); }));
}

function typesense_delete_set_button($set, array $users, $off){
	return typesense_button('data', typesense_t('Delete'), 'tsp-btn-small tsp-btn-remove', [
		'title' => typesense_t('Delete “%s”?', $set),
		'text' => typesense_t('All its synonyms will be deleted.%s', ($users ? typesense_t(' They will no longer apply in: %s.', implode(', ', array_column($users, 'name'))) : '')),
		'ok' => typesense_t('Delete set'),
		'danger' => 1,
		'after' => json_encode(['view' => 'sets']),
	], $off, ['op' => 'delete-set', 'set' => $set]);
}

function typesense_view_sets($manager, array $in, $off){
	$sets = $manager->read_sets();
	$collections = $manager->read_collections();

	$html = typesense_heading(typesense_t('Synonyms'), '', typesense_toggle('tsp-new-set', typesense_t('Create set'), false));
	$html .= typesense_drawer('tsp-new-set', typesense_data_form(['op' => 'create-set'],
		typesense_input('tsp-set-name', 'ts_d[set]', typesense_t('Name'), '', typesense_t('Without spaces or accents'), 'required maxlength="100" pattern="[A-Za-z0-9_\-][A-Za-z0-9_.\-]*" title="'.typesense_t('Unaccented letters, numbers, hyphens, underscores or periods').'"')
		.'<div class="tsp-wide"><button type="submit" class="tsp-btn tsp-btn-primary"'.($off ? ' disabled' : '').'>'.typesense_t('Create set').'</button></div>'), false);
	if(!$sets){
		return typesense_card($html.'<p class="tsp-empty">'.typesense_t('No synonyms yet. They let “sneakers” also find “trainers”.').'</p>');
	}
	$html .= '<table class="tsp-table" aria-label="'.typesense_t('Synonym sets').'"><thead><tr><th scope="col">'.typesense_t('Set').'</th><th scope="col">'.typesense_t('Synonyms').'</th><th scope="col">'.typesense_t('Collections that use it').'</th><th scope="col">'.typesense_t('Actions').'</th></tr></thead><tbody>';
	foreach($sets as $set){
		$users = typesense_set_users($collections, $set['name']);
		$html .= '<tr><th scope="row">'.typesense_link($set['name'], ['view' => 'set', 'set' => $set['name']]).'</th><td data-label="'.typesense_t('Synonyms').'">'.count($set['items']).'</td>';
		$html .= '<td data-label="'.typesense_t('Collections').'">'.($users ? typesense_e(implode(', ', array_column($users, 'name'))) : typesense_chip(typesense_t('None: not applied'), 'warn')).'</td>';
		$html .= '<td>'.typesense_delete_set_button($set['name'], $users, $off).'</td></tr>';
	}
	return typesense_card($html.'</tbody></table>');
}

function typesense_view_set($manager, array $in, $off){
	$set = $manager->read_set($in);
	$collections = $manager->read_collections();
	$users = typesense_set_users($collections, $set['name']);
	$here = ['view' => 'set', 'set' => $set['name']];
	$edit = isset($in['item']) && is_string($in['item']) ? $in['item'] : '';
	$current = null;

	$html = typesense_link(typesense_t('Synonyms'), ['view' => 'sets'], 'tsp-back').'<div class="tsp-card"><div class="tsp-head"><h3 tabindex="-1">'.typesense_e($set['name']).'</h3>'.typesense_delete_set_button($set['name'], $users, $off).'</div>';

	if($set['items']){
		$html .= '<table class="tsp-table" aria-label="'.typesense_t('Synonyms').'"><thead><tr><th scope="col">'.typesense_t('When searching').'</th><th scope="col">'.typesense_t('Also finds').'</th><th scope="col">'.typesense_t('Actions').'</th></tr></thead><tbody>';
		foreach($set['items'] as $item){
			if($item['id'] === $edit){
				$current = $item;
			}
			$words = implode(', ', $item['synonyms']);
			$one_way = !empty($item['root']);
			$html .= '<tr><th scope="row">'.typesense_e($one_way ? $item['root'] : $words).'</th><td data-label="'.typesense_t('Also finds').'">'.($one_way ? typesense_e($words) : typesense_t('Any of the others')).'</td><td><div class="tsp-row-actions">';
			$html .= typesense_link(typesense_t('Edit'), $here + ['item' => $item['id']], 'tsp-btn tsp-btn-small');
			$html .= typesense_button('data', typesense_t('Delete'), 'tsp-btn-small tsp-btn-remove', [
				'title' => typesense_t('Delete these synonyms?'), 'text' => ($one_way ? $item['root'].': ' : '').$words, 'ok' => typesense_t('Delete'), 'danger' => 1, 'after' => json_encode($here),
			], $off, ['op' => 'delete-synonym', 'set' => $set['name'], 'id' => $item['id']]).'</div></td></tr>';
		}
		$html .= '</tbody></table>';
	}
	$html .= '</div>';

	$one_way = $current && !empty($current['root']);
	$html .= '<details class="tsp-card tsp-fold"'.($current || !$set['items'] ? ' open' : '').($current ? ' data-focus' : '').'><summary>'.($current ? typesense_t('Edit synonyms') : typesense_t('Add synonyms')).'</summary>';
	$body = '<fieldset class="tsp-field tsp-wide"><legend>'.typesense_t('How they apply').'</legend><div class="tsp-options">';
	$body .= typesense_option('radio', 'ts_d[kind]', 'multi', !$one_way, typesense_t('In every direction'), typesense_t('Any word finds the others'));
	$body .= typesense_option('radio', 'ts_d[kind]', 'one-way', $one_way, typesense_t('One way'), typesense_t('Only the main word finds the others')).'</div></fieldset>';
	$body .= '<div class="tsp-one-way">'.typesense_input('tsp-syn-root', 'ts_d[root]', typesense_t('Main word'), $one_way ? $current['root'] : '', '', 'maxlength="200"').'</div>';
	$body .= typesense_input('tsp-syn-words', 'ts_d[synonyms]', typesense_t('Words'), $current ? implode(', ', $current['synonyms']) : '', typesense_t('Separated by commas'), 'required maxlength="8000"');
	$body .= '<div class="tsp-wide tsp-actions"><button type="submit" class="tsp-btn tsp-btn-primary"'.($off ? ' disabled' : '').'>'.typesense_t('Save synonyms').'</button>'.($current ? typesense_link(typesense_t('Cancel'), $here, 'tsp-btn') : '').'</div>';
	$html .= typesense_data_form(['op' => 'save-synonym', 'set' => $set['name']] + ($current ? ['id' => $current['id']] : []), $body, $here).'</details>';

	$html .= '<div class="tsp-card"><div class="tsp-head"><h4>'.typesense_t('Collections that use it').'</h4></div><div class="tsp-body">';
	if(!$collections){
		return $html.'<p class="tsp-note">'.typesense_t('No collections yet').'</p></div></div>';
	}
	$used = array_column($users, 'name');
	$body = '<fieldset class="tsp-field tsp-wide"><legend class="tsp-sr">'.typesense_t('Collections').'</legend><div class="tsp-options">';
	foreach($collections as $c){
		$body .= typesense_option('checkbox', 'ts_d[collections][]', $c['name'], in_array($c['name'], $used, true), $c['name']);
	}
	$body .= '</div></fieldset><div class="tsp-wide">';
	$body .= '<button type="submit" class="tsp-btn tsp-btn-primary"'.($off ? ' disabled' : '').'>'.typesense_t('Save collections').'</button></div>';
	$html .= typesense_data_form(['op' => 'link-set', 'set' => $set['name']], $body, $here);
	return $html.'<details class="tsp-more"><summary>'.typesense_t('With Laravel Scout').'</summary><p class="tsp-note">'.typesense_t('Recreating a collection loses this link. To keep it, add %s to its <code>collection-schema</code>.', '<code>\'synonym_sets\' =&gt; ['.typesense_e(var_export($set['name'], true)).']</code>').'</p></details></div></div>';
}
