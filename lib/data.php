<?php

trait Typesense_Data {
	private static $field_types = [
		'string', 'string[]', 'int32', 'int32[]', 'int64', 'int64[]', 'float', 'float[]',
		'bool', 'bool[]', 'geopoint', 'geopoint[]', 'object', 'object[]', 'auto', 'string*',
	];

	public static function field_types(){
		return self::$field_types;
	}

	public static function data_spec(array $in){
		$op = self::text($in, 'op', 40);

		switch($op){
			case 'create-collection':
				$schema = self::text($in, 'schema', 40000);
				$json = json_decode($schema, true);
				if(!is_array($json) || !isset($json['name'], $json['fields'])){
					throw new InvalidArgumentException(typesense_t('The schema must be valid JSON with “name” and “fields”.'));
				}
				if(!is_array($json['fields']) || !$json['fields']){
					throw new InvalidArgumentException(typesense_t('The schema needs at least one field in “fields”.'));
				}
				// Send the original text: re-encoding it would turn {} into []
				return ['op' => $op, 'name' => self::new_name($json['name']), 'schema' => $schema];

			case 'delete-collection':
				return ['op' => $op, 'name' => self::name($in, 'name')];

			case 'save-field':
				$spec = ['op' => $op, 'collection' => self::name($in, 'collection'), 'name' => self::name($in, 'name'), 'type' => self::text($in, 'type', 20)];
				if($spec['name'] === 'id'){
					throw new InvalidArgumentException(typesense_t('Typesense reserves the “id” field and does not allow changing it.'));
				}
				if(!in_array($spec['type'], self::$field_types, true)){
					throw new InvalidArgumentException(typesense_t('Choose a type from the list.'));
				}
				foreach(['facet', 'sort', 'optional', 'infix', 'stem'] as $flag){
					$spec[$flag] = !empty($in[$flag]);
				}
				if(($spec['infix'] || $spec['stem']) && strpos($spec['type'], 'string') !== 0){
					throw new InvalidArgumentException(typesense_t('Searching inside words and by word stem only works on text fields.'));
				}
				return $spec;

			case 'drop-field':
				return ['op' => $op, 'collection' => self::name($in, 'collection'), 'name' => self::name($in, 'name')];

			case 'create-set':
				return ['op' => $op, 'set' => self::new_name(isset($in['set']) ? $in['set'] : '')];

			case 'delete-set':
				return ['op' => $op, 'set' => self::name($in, 'set')];

			case 'save-synonym':
				$one_way = isset($in['kind']) && $in['kind'] === 'one-way';
				if($one_way && (!isset($in['root']) || !is_string($in['root']) || trim($in['root']) === '')){
					throw new InvalidArgumentException(typesense_t('Enter the main word.'));
				}
				$words = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,\r\n]+/', self::text($in, 'synonyms', 8000))), 'strlen')));
				if(count($words) < ($one_way ? 1 : 2) || count($words) > 200){
					throw new InvalidArgumentException($one_way ? typesense_t('Enter at least one alternative, up to 200.') : typesense_t('Enter at least two equivalent words, up to 200.'));
				}
				return [
					'op' => $op, 'set' => self::name($in, 'set'),
					'id' => empty($in['id']) ? '' : self::name($in, 'id'),
					'root' => $one_way ? trim(self::text($in, 'root', 200)) : '',
					'synonyms' => $words,
				];

			case 'delete-synonym':
				return ['op' => $op, 'set' => self::name($in, 'set'), 'id' => self::name($in, 'id')];

			case 'link-set':
				$collections = isset($in['collections']) && is_array($in['collections']) ? array_values($in['collections']) : [];
				foreach($collections as $i => $unused){
					self::name($collections, $i);
				}
				return ['op' => $op, 'set' => self::name($in, 'set'), 'collections' => $collections];
		}
		throw new InvalidArgumentException(typesense_t('Invalid action.'));
	}

	private static function text(array $in, $key, $max){
		$value = isset($in[$key]) && is_string($in[$key]) ? $in[$key] : '';
		if(trim($value) === '' || strlen($value) > $max || !preg_match('//u', $value)){
			throw new InvalidArgumentException(strlen($value) > $max ? typesense_t('The text is too long.') : typesense_t('A required value is missing.'));
		}
		return $value;
	}

	private static function name(array $in, $key){
		$value = self::text($in, $key, 300);
		if($value === '.' || $value === '..' || preg_match('/\p{C}/u', $value)){
			throw new InvalidArgumentException(typesense_t('That name is not valid.'));
		}
		return $value;
	}

	private static function new_name($value){
		if(!is_string($value) || !preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,99}$/D', $value)){
			throw new InvalidArgumentException(typesense_t('Use a name of up to 100 unaccented letters, numbers, hyphens, underscores or periods.'));
		}
		return $value;
	}

	public function data(array $in){
		return $this->operate('data', function() use ($in){
			$this->require_installed();
			$s = self::data_spec($in);

			switch($s['op']){
				case 'create-collection':
					$this->send('POST', '/collections', $s['schema']);
					return typesense_t('Collection “%s” created', $s['name']);

				case 'delete-collection':
					$this->step(typesense_t('Deleting collection “%s”', $s['name']), 30);
					$this->send('DELETE', '/collections/'.rawurlencode($s['name']), null, 3600);
					return typesense_t('Collection “%s” deleted', $s['name']);

				case 'save-field':
					return $this->save_field($s);

				case 'drop-field':
					$this->alter($s['collection'], [['name' => $s['name'], 'drop' => true]]);
					return typesense_t('Field “%s” removed from “%s”', $s['name'], $s['collection']);

				case 'create-set':
					// PUT replaces: without this it would empty an existing set
					if(in_array($s['set'], $this->set_names(), true)){
						throw new RuntimeException(typesense_t('A set named “%s” already exists.', $s['set']));
					}
					$this->send('PUT', '/synonym_sets/'.rawurlencode($s['set']), ['items' => []]);
					return typesense_t('Set “%s” created. Add synonyms and choose the collections that will use it', $s['set']);

				case 'delete-set':
					$this->link_set($s['set'], []);
					$this->send('DELETE', '/synonym_sets/'.rawurlencode($s['set']));
					return typesense_t('Set “%s” deleted', $s['set']);

				case 'save-synonym':
					$path = '/synonym_sets/'.rawurlencode($s['set']).'/items/';
					$item = [];
					if($s['id'] !== ''){
						$item = array_intersect_key($this->send('GET', $path.rawurlencode($s['id'])), ['locale' => 1, 'symbols_to_index' => 1]);
					}
					$item['synonyms'] = $s['synonyms'];
					if($s['root'] !== ''){
						$item['root'] = $s['root'];
					}
					$this->send('PUT', $path.rawurlencode($s['id'] === '' ? 'syn-'.bin2hex(random_bytes(5)) : $s['id']), $item);
					return typesense_t('Synonyms saved in “%s”', $s['set']);

				case 'delete-synonym':
					$this->send('DELETE', '/synonym_sets/'.rawurlencode($s['set']).'/items/'.rawurlencode($s['id']));
					return typesense_t('Synonyms deleted from “%s”', $s['set']);
			}
			$changed = $this->link_set($s['set'], $s['collections']);
			return $changed ? typesense_t('Collections for “%s” updated', $s['set']) : typesense_t('There were no changes to the collections for “%s”', $s['set']);
		});
	}

	private function save_field(array $s){
		$field = ['name' => $s['name'], 'type' => $s['type']];
		$changes = [];
		foreach($this->send('GET', '/collections/'.rawurlencode($s['collection']))['fields'] as $old){
			if($old['name'] !== $s['name']){
				continue;
			}
			if(isset($old['embed']) || isset($old['reference'])){
				// Typesense hides the model credentials: recreating the field would lose them
				throw new RuntimeException(typesense_t('This field generates vectors or references another collection. Change it through the API.'));
			}
			$changes[] = ['name' => $s['name'], 'drop' => true];
			$keep = ['index', 'store', 'locale'];
			if($old['type'] === $s['type']){
				$keep = array_merge($keep, ['stem_dictionary', 'truncate_len', 'range_index', 'num_dim', 'vec_dist', 'hnsw_params', 'token_separators', 'symbols_to_index']);
			}
			$field += array_filter(array_intersect_key($old, array_flip($keep)), function($value){ return $value !== '' && $value !== []; });
		}

		$field['facet'] = $s['facet'];
		$field['optional'] = $s['optional'];
		if($s['sort'] || $changes){
			$field['sort'] = $s['sort'];
		}
		if(strpos($s['type'], 'string') === 0){
			$field['infix'] = $s['infix'];
			$field['stem'] = $s['stem'];
		}
		$edited = (bool) $changes;
		$changes[] = $field;
		$this->alter($s['collection'], $changes);
		return $edited ? typesense_t('Field “%s” updated in “%s”', $s['name'], $s['collection']) : typesense_t('Field “%s” added to “%s”', $s['name'], $s['collection']);
	}

	private function alter($collection, array $fields){
		$this->step(typesense_t('Changing the schema of “%s”', $collection), 30);
		$this->send('PATCH', '/collections/'.rawurlencode($collection), ['fields' => $fields], 3600);
	}

	private function set_names(){
		return array_column($this->send('GET', '/synonym_sets'), 'name');
	}

	private function link_set($set, array $wanted){
		$known = $this->set_names();
		if(!in_array($set, $known, true)){
			throw new RuntimeException(typesense_t('The set “%s” no longer exists.', $set));
		}
		$collections = $this->send('GET', '/collections?exclude_fields=fields');
		if(array_diff($wanted, array_column($collections, 'name'))){
			throw new RuntimeException(typesense_t('One of the chosen collections no longer exists.'));
		}
		$changed = 0;
		foreach($collections as $c){
			$has = isset($c['synonym_sets']) ? $c['synonym_sets'] : [];
			$want = in_array($c['name'], $wanted, true);
			if(in_array($set, $has, true) === $want){
				continue;
			}
			$sets = array_diff($has, [$set]);
			if($want){
				$sets[] = $set;
			}
			// Typesense rejects the whole list if it names a set that no longer exists
			$this->send('PATCH', '/collections/'.rawurlencode($c['name']), ['synonym_sets' => array_values(array_intersect($sets, $known))]);
			$changed++;
		}
		return $changed;
	}

	private function send($method, $path, $body = null, $timeout = 60){
		return self::checked($this->api($method, $path, $body, $timeout));
	}

	private static function checked(array $res){
		if($res['code'] >= 200 && $res['code'] < 300 && is_array($res['json'])){
			return $res['json'];
		}
		$detail = isset($res['json']['message']) && is_string($res['json']['message']) ? $res['json']['message'] : 'HTTP '.$res['code'];
		throw new RuntimeException(typesense_t('Typesense replied: %s', $detail));
	}

	private function ensure_panel_key(array $keys){
		$path = $this->base.'/panel/panel-key.json';
		$saved = $this->panel_key();
		$valid = false;
		$others = [];
		foreach($keys as $key){
			if($key['description'] !== self::PANEL_KEY_NAME){
				$others[] = $key;
			}elseif($saved && (int) $key['id'] === $saved['id'] && $key['actions'] == self::PANEL_ACTIONS && strpos($saved['value'], (string) $key['value_prefix']) === 0){
				$valid = true;
			}else{
				$this->api('DELETE', '/keys/'.(int) $key['id']);
			}
		}
		if(!$valid){
			$new = $this->send('POST', '/keys', ['description' => self::PANEL_KEY_NAME, 'actions' => self::PANEL_ACTIONS, 'collections' => ['*']]);
			$this->write_file($path, json_encode(['id' => (int) $new['id'], 'value' => $new['value']]), 0640);
		}
		return $others;
	}

	private function panel_key(){
		$raw = @file_get_contents($this->base.'/panel/panel-key.json');
		$key = $raw === false ? null : json_decode($raw, true);
		return isset($key['id'], $key['value']) ? $key : null;
	}

	private function read($method, $path, $body = null){
		$key = $this->panel_key();
		if(!$key){
			throw new RuntimeException(typesense_t('The panel does not have access to the data yet. Press “Check for updates”.'));
		}
		try{
			$res = $this->api($method, $path, $body, 15, $key['value']);
		}catch(RuntimeException $e){
			throw new RuntimeException(typesense_t('Typesense is not responding. Check that it is running.'));
		}
		if($res['code'] === 401 || $res['code'] === 403){
			throw new RuntimeException(typesense_t('The panel\'s access is no longer valid. Press “Check for updates”.'));
		}
		return self::checked($res);
	}

	public function read_stats(){
		$collections = $this->read_collections();
		return [
			'stats' => $this->read('GET', '/stats.json'),
			'collections' => count($collections),
			'documents' => array_sum(array_column($collections, 'num_documents')),
			'memory' => $this->read_memory(),
		];
	}

	// Null if it cannot be read, as with panel keys from before this permission: the rest still shows
	public function read_memory(){
		try{
			$m = $this->read('GET', '/metrics.json');
		}catch(RuntimeException $e){
			return null;
		}
		if(empty($m['system_memory_total_bytes']) || !isset($m['system_memory_used_bytes'], $m['typesense_memory_resident_bytes'])){
			return null;
		}
		$state = $this->state();
		$total = (float) $m['system_memory_total_bytes'];
		return [
			'total' => $total,
			'used' => min($total, (float) $m['system_memory_used_bytes']), // Includes swap, so it can go over
			'typesense' => (float) $m['typesense_memory_resident_bytes'],
			'limit' => empty($state['memory']['limit_mb']) ? 0 : $state['memory']['limit_mb'] * 1048576,
		];
	}

	public function read_collections(){
		$list = $this->read('GET', '/collections?exclude_fields=fields');
		usort($list, function($a, $b){ return strcasecmp($a['name'], $b['name']); });
		return $list;
	}

	public function read_collection(array $in){
		return $this->read('GET', '/collections/'.rawurlencode(self::name($in, 'name')));
	}

	public function read_sets(){
		$list = $this->read('GET', '/synonym_sets');
		usort($list, function($a, $b){ return strcasecmp($a['name'], $b['name']); });
		return $list;
	}

	public function read_set(array $in){
		return $this->read('GET', '/synonym_sets/'.rawurlencode(self::name($in, 'set')));
	}

	public function read_search(array $in){
		$get = function($name) use ($in){
			$value = isset($in[$name]) && is_string($in[$name]) ? trim($in[$name]) : '';
			if(strlen($value) > 2000){
				throw new InvalidArgumentException(typesense_t('The search is too long.'));
			}
			return $value;
		};
		$collection = $this->read_collection($in);
		$text = [];
		$vectors = [];
		foreach($collection['fields'] as $field){
			if(in_array($field['type'], ['string', 'string[]'], true) && !empty($field['index']) && strpos($field['name'], '*') === false){
				$text[] = $field['name'];
			}
			if($field['type'] === 'float[]'){
				$vectors[] = $field['name'];
			}
		}

		$page = max(1, min(1000, (int) $get('page')));
		$search = ['collection' => $collection['name'], 'q' => $get('q') === '' ? '*' : $get('q'), 'per_page' => 10, 'page' => $page];
		$search['query_by'] = $get('query_by') === '' ? implode(',', $text) : $get('query_by');
		if($search['query_by'] === ''){
			if($search['q'] !== '*'){
				throw new InvalidArgumentException(typesense_t('This collection has no text fields to search in.'));
			}
			unset($search['query_by']);
		}
		foreach(['filter_by', 'sort_by'] as $name){
			if($get($name) !== ''){
				$search[$name] = $get($name);
			}
		}
		if($vectors){
			$search['exclude_fields'] = implode(',', $vectors);
		}

		$res = $this->read('POST', '/multi_search', ['searches' => [$search]]);
		$result = isset($res['results'][0]) ? $res['results'][0] : [];
		if(!isset($result['hits'])){
			throw new RuntimeException(typesense_t('Typesense replied: %s', (isset($result['error']) ? $result['error'] : typesense_t('unexpected result'))));
		}
		return $result + ['page' => $page, 'query_by' => isset($search['query_by']) ? $search['query_by'] : ''];
	}
}
