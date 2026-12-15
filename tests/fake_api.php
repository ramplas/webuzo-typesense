<?php
// Imita la API de Typesense 30.2 que usa el plugin, según su código fuente
// (core_api.cpp, auth_manager.cpp, synonym_index_manager.cpp y collection.cpp).
class Fake_Api {
	public $db = ['keys' => [], 'next' => 1, 'collections' => [], 'sets' => [], 'docs' => []];
	public $log = [];

	private static function res($code, $json){ return ['code' => $code, 'body' => json_encode($json)]; }
	private static function err($code, $message){ return self::res($code, ['message' => $message]); }

	// route_path::_get_action()
	private static function action($method, array $parts){
		if($parts[0] === 'multi_search'){ return 'documents:search'; }
		$names = []; $id = false;
		foreach($parts as $i => $p){ if($i % 2){ $id = true; }else{ $names[] = $p; } }
		$ops = ['GET' => $id ? 'get' : 'list', 'POST' => 'create', 'PUT' => 'upsert', 'DELETE' => 'delete', 'PATCH' => 'update'];
		return implode('/', $names).':'.$ops[$method];
	}

	public function handle($method, $url, $body, $key){
		$parts = array_map('rawurldecode', explode('/', trim(parse_url($url, PHP_URL_PATH), '/')));
		$this->log[] = $method.' '.implode('/', $parts);
		if(!preg_match('/^[0-9a-f]{64}$/', $key)){
			$mine = array_filter($this->db['keys'], function($k) use ($key){ return $k['value'] === $key; });
			$mine = reset($mine);
			if(!$mine || !array_intersect(['*', self::action($method, $parts)], $mine['actions'])){ return self::err(401, 'Forbidden'); }
		}
		$in = $body === null ? null : json_decode($body, true);
		$db = &$this->db;
		$a = isset($parts[1]) ? $parts[1] : null;

		switch($parts[0]){
			case 'keys':
				if($method === 'POST'){
					// El panel usa su propia numeración para no mover la de las pruebas
					$panel = strpos($in['description'], 'Panel') === 0; $id = $panel ? 900 + count($this->log) : $db['next']++;
					$db['keys'][$id] = $in + ['id' => $id, 'expires_at' => 64723363199, 'value' => ($panel ? 'PANL' : 'SECRETO').$id];
					return self::res(201, $db['keys'][$id]);
				}
				if($method === 'DELETE'){
					if(!isset($db['keys'][$a])){ return self::err(404, 'Not found'); }
					unset($db['keys'][$a]); return self::res(200, ['id' => (int) $a]);
				}
				return self::res(200, ['keys' => array_map(function($k){ $k['value_prefix'] = substr($k['value'], 0, 4); unset($k['value']); return $k; }, array_values($db['keys']))]);

			case 'collections':
				if($a === null && $method === 'POST'){
					if(isset($db['collections'][$in['name']])){ return self::err(409, 'A collection with name `'.$in['name'].'` already exists.'); }
					foreach($in['fields'] as $f){ if(!isset($f['type'])){ return self::err(400, 'Wrong format for `fields`.'); } }
					$db['collections'][$in['name']] = $in + ['num_documents' => 0, 'created_at' => time(), 'synonym_sets' => [], 'default_sorting_field' => ''];
					foreach($db['collections'][$in['name']]['fields'] as &$f){ $f = $this->field($f); }
					return self::res(201, $in);
				}
				if($a === null){
					return self::res(200, array_map(function($c) use ($url){ if(strpos($url, 'exclude_fields=fields')){ unset($c['fields']); } return $c; }, array_values($db['collections'])));
				}
				if(!isset($db['collections'][$a])){ return self::err(404, 'Collection not found'); }
				$c = &$db['collections'][$a];
				if($method === 'GET'){ return self::res(200, $c); }
				if($method === 'DELETE'){ $old = $c; unset($c, $db['collections'][$a]); return self::res(200, $old); }
				if(isset($in['synonym_sets'])){
					foreach($in['synonym_sets'] as $s){ if(!isset($db['sets'][$s])){ return self::err(404, 'Synonym set `'.$s.'` not found.'); } }
					$c['synonym_sets'] = $in['synonym_sets'];
				}
				if(isset($in['fields'])){
					$fields = array_column($c['fields'], null, 'name');
					foreach($in['fields'] as $f){
						if(isset($f['drop'])){
							if(!isset($fields[$f['name']])){ return self::err(400, 'Field `'.$f['name'].'` is not part of collection schema.'); }
							unset($fields[$f['name']]);
						}elseif(isset($fields[$f['name']])){
							return self::err(400, 'Field `'.$f['name'].'` is already part of the schema: To change this field, drop it first before adding it back to the schema.');
						}elseif(empty($f['optional']) && $c['num_documents'] && $f['name'] === 'nuevo'){
							return self::err(400, 'Field `nuevo` has been declared in the schema, but is not found in the documents already present in the collection. If you still want to add this field, set it as `optional: true`.');
						}else{ $fields[$f['name']] = $this->field($f); }
					}
					$c['fields'] = array_values($fields);
				}
				return self::res(200, $in);

			case 'synonym_sets':
				$view = function($name) use (&$db){ return ['items' => array_values($db['sets'][$name]), 'name' => $name]; };
				if($a === null){ return self::res(200, array_map($view, array_keys($db['sets']))); }
				if(!isset($parts[2])){
					if($method === 'PUT'){ $db['sets'][$a] = []; return self::res(200, $view($a)); }
					if(!isset($db['sets'][$a])){ return self::err(404, 'Synonym index not found'); }
					if($method === 'GET'){ return self::res(200, $view($a)); }
					unset($db['sets'][$a]); return self::res(200, ['name' => $a]);
				}
				if(!isset($db['sets'][$a])){ return self::err(404, 'Synonym index not found'); }
				if($method === 'PUT'){
					if(isset($in['symbols_to_index']) && !$in['symbols_to_index']){ return self::err(400, 'Synonym `symbols_to_index` should be an array of strings.'); }
					$db['sets'][$a][$parts[3]] = ['id' => $parts[3]] + $in + ['root' => '']; return self::res(200, $in);
				}
				if(!isset($db['sets'][$a][$parts[3]])){ return self::err(404, 'Could not find that `id`.'); }
				if($method === 'GET'){ return self::res(200, $db['sets'][$a][$parts[3]]); }
				unset($db['sets'][$a][$parts[3]]); return self::res(200, ['id' => $parts[3]]);

			case 'multi_search':
				$s = $in['searches'][0];
				if(isset($s['filter_by']) && $s['filter_by'] === 'malo'){ return self::res(200, ['results' => [['code' => 400, 'error' => 'Could not parse the filter query.']]]); }
				if($s['q'] !== '*' && empty($s['query_by'])){ return self::res(200, ['results' => [['code' => 400, 'error' => 'No search fields specified for the query.']]]); }
				$words = [mb_strtolower($s['q'])];
				foreach($db['collections'][$s['collection']]['synonym_sets'] as $set){
					foreach(isset($db['sets'][$set]) ? $db['sets'][$set] : [] as $item){
						if($item['root'] === $words[0] || (!$item['root'] && in_array($words[0], $item['synonyms'], true))){ $words = array_merge($words, $item['synonyms']); }
					}
				}
				$hits = [];
				foreach(isset($db['docs'][$s['collection']]) ? $db['docs'][$s['collection']] : [] as $doc){
					if($s['q'] === '*'){ $hits[] = ['document' => $doc, 'highlights' => []]; continue; }
					foreach(explode(',', $s['query_by']) as $f){
						foreach($words as $w){
							if(isset($doc[$f]) && is_string($doc[$f]) && mb_stripos($doc[$f], $w) !== false){
								$hits[] = ['document' => $doc, 'highlights' => [['field' => $f, 'snippet' => preg_replace('/'.preg_quote($w, '/').'/iu', '<mark>$0</mark>', $doc[$f])]]]; continue 3;
							}
						}
					}
				}
				return self::res(200, ['results' => [['found' => count($hits), 'search_time_ms' => 2, 'hits' => array_slice($hits, ($s['page'] - 1) * 10, 10)]]]);

			case 'metrics.json':
				return self::res(200, ['system_cpu_active_percentage' => '7.00', 'system_disk_total_bytes' => '107374182400', 'system_disk_used_bytes' => '85899345920', 'system_memory_total_bytes' => '8589934592', 'system_memory_used_bytes' => '3865470566', 'typesense_memory_active_bytes' => '146800640', 'typesense_memory_resident_bytes' => '2147483648']);
			case 'stats.json':
				return self::res(200, ['pending_write_batches' => 0, 'search_latency_ms' => 3.4, 'search_95Percentile_latency_ms' => 9, 'search_requests_per_second' => 2.3, 'write_requests_per_second' => 0.4, 'requests_per_second' => new stdClass]);
		}
		return self::err(404, 'Not Found');
	}

	private function field(array $f){
		$number = in_array($f['type'], ['int32', 'int64', 'float', 'bool'], true);
		return $f + ['facet' => false, 'optional' => false, 'index' => true, 'sort' => $number, 'infix' => false, 'locale' => '', 'stem' => false, 'store' => true, 'truncate_len' => 100, 'stem_dictionary' => ''];
	}
}
