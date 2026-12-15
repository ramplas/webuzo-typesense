<?php

function typesense_langs(){
	return ['en' => 'English', 'es' => 'Español'];
}

function typesense_lang($set = null){
	static $lang = null;

	if($set === null && $lang === null){
		$set = isset($_COOKIE['webuzo_typesense_lang']) && is_string($_COOKIE['webuzo_typesense_lang']) ? $_COOKIE['webuzo_typesense_lang'] : 'en';
	}
	if($set !== null){
		$lang = isset(typesense_langs()[$set]) ? $set : 'en';
	}
	return $lang;
}

function typesense_t($text, ...$args){
	static $catalogs = [];

	$lang = typesense_lang();
	if(!isset($catalogs[$lang])){
		$catalogs[$lang] = $lang === 'en' ? [] : include(dirname(__DIR__).'/lang/'.$lang.'.php');
	}
	$out = isset($catalogs[$lang][$text]) ? $catalogs[$lang][$text] : $text;
	if($args){
		$out = vsprintf($out, $args);
	}
	typesense_message_parts($out, [$text, $args]);
	return $out;
}

function typesense_message_parts($message, $made = null){
	static $known = [];

	if($made !== null){
		$known[$message] = $made;
		return null;
	}
	if(!is_string($message) || !isset($known[$message])){
		return $message;
	}
	return ['text' => $known[$message][0], 'args' => array_map('typesense_message_parts', $known[$message][1])];
}

function typesense_message($parts){
	if(!is_array($parts)){
		return (string) $parts;
	}
	return typesense_t($parts['text'], ...array_map('typesense_message', $parts['args']));
}
