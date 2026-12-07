<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

// Not a page: nothing to run when the file is requested directly.
if (!defined('DOL_VERSION') && PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit;
}

/**
 * \file    class/embelcotaxschemavalidator.class.php
 * \ingroup embelcotax
 * \brief   Local validation of a Belcotax-on-web 2.0 JSON Lines file against
 *          the official JSON schemas shipped in schemas/<year>/, plus the
 *          file-level and business rules of the 281.50 form.
 *
 * Implements the subset of JSON Schema 2020-12 used by the official schemas:
 * type, const, enum, oneOf, pattern, minLength, maxLength, minimum, maximum,
 * multipleOf, required, properties, additionalProperties (false),
 * minProperties, items, minItems, maxItems, $ref (#/$defs/…), format "date".
 * The FPS vocabulary (unit, zoneType, entities, role, mask) is descriptive
 * and ignored. A property marked readOnly is reported (computed by the FPS).
 */

class EmbelcotaxSchemaValidator
{
	/** @var array<string,array<string,mixed>> schema id (without language suffix) => schema */
	private $schemas = array();

	/**
	 * @param string|string[] $dirs Directory (or directories) of the JSON schemas
	 */
	public function __construct($dirs)
	{
		foreach ((array) $dirs as $dir) {
			foreach ((array) glob(rtrim($dir, '/') . '/*.json') as $file) {
				$schema = json_decode((string) file_get_contents($file), true);
				if (is_array($schema) && !empty($schema['$id'])) {
					$this->schemas[self::baseId($schema['$id'])] = $schema;
				}
			}
		}
	}

	/**
	 * Schema id without its optional language suffix (:fr, :nl, :de).
	 *
	 * @param string $id Schema id
	 * @return string
	 */
	public static function baseId($id)
	{
		return preg_replace('/:(fr|nl|de)$/', '', (string) $id);
	}

	/**
	 * @param string $id Schema id
	 * @return bool
	 */
	public function hasSchema($id)
	{
		return isset($this->schemas[self::baseId($id)]);
	}

	/**
	 * Validate one document against the schema named by its "$s".
	 *
	 * @param mixed $doc Decoded document
	 * @return string[] Errors (empty when valid)
	 */
	public function validateDocument($doc)
	{
		if (!is_array($doc) || !isset($doc['$s']) || !is_string($doc['$s'])) {
			return array('$s: missing schema identifier');
		}
		$base = self::baseId($doc['$s']);
		if (!isset($this->schemas[$base])) {
			return array('$s: unknown schema ' . $doc['$s']);
		}
		$schema = $this->schemas[$base];
		$errors = array();
		$this->validate($doc, $schema, $schema, '', $errors);
		return $errors;
	}

	/**
	 * Validate a whole JSON Lines content.
	 *
	 * @param string $content File content
	 * @return array<int,array{line:int,key:string,errors:string[]}> Problems per line
	 */
	public function validateFile($content)
	{
		$problems = array();
		$keys = array();
		$resources = array();
		$fiches = array();
		$n = 0;
		foreach (preg_split('/\r?\n/', (string) $content) as $line) {
			$n++;
			if (trim($line) === '') {
				continue;
			}
			$doc = json_decode($line, true);
			if (!is_array($doc)) {
				$problems[] = array('line' => $n, 'key' => '', 'errors' => array('invalid JSON: ' . json_last_error_msg()));
				continue;
			}
			$errors = $this->validateDocument($doc);
			$key = isset($doc['k']) && is_string($doc['k']) ? $doc['k'] : '';
			if ($key !== '') {
				if (isset($keys[$key])) {
					$errors[] = 'k: duplicate key in the file (line ' . $keys[$key] . ')';
				} else {
					$keys[$key] = $n;
				}
			}
			$s = self::baseId((string) ($doc['$s'] ?? ''));
			if (strpos($s, 'urn:r:d:') === 0) {
				$resources[$key] = $s;
			} elseif (strpos($s, 'urn:f:d:') === 0) {
				$fiches[] = array($n, $doc);
				$errors = array_merge($errors, self::businessRules($doc));
			}
			if (!empty($errors)) {
				$problems[] = array('line' => $n, 'key' => $key, 'errors' => $errors);
			}
		}
		// Each form must reference resources of the right kind present in the file.
		foreach ($fiches as $item) {
			list($line, $doc) = $item;
			$errors = array();
			foreach (array('d' => array('urn:r:d:o:1', 'urn:r:d:p:1'), 'b' => array('urn:r:d:o:1', 'urn:r:d:p:1'), 'c' => array('urn:r:d:c:1')) as $zone => $allowed) {
				$ref = isset($doc[$zone]) && is_string($doc[$zone]) ? $doc[$zone] : '';
				if ($ref === '') {
					continue;
				}
				if (!isset($resources[$ref])) {
					$errors[] = $zone . ': resource "' . $ref . '" not found in the file';
				} elseif (!in_array($resources[$ref], $allowed, true)) {
					$errors[] = $zone . ': resource "' . $ref . '" has the wrong type';
				}
			}
			if (!empty($errors)) {
				$problems[] = array('line' => $line, 'key' => (string) ($doc['k'] ?? ''), 'errors' => $errors);
			}
		}
		usort($problems, function ($x, $y) {
			return $x['line'] - $y['line'];
		});
		return $problems;
	}

	/**
	 * Business rules of the 281.50 form (brochure BOW 2.0, § 6.17.2).
	 *
	 * @param array<string,mixed> $doc Form
	 * @return string[]
	 */
	public static function businessRules(array $doc)
	{
		$errors = array();
		if (strpos(self::baseId((string) ($doc['$s'] ?? '')), ':50:') === false) {
			return $errors;
		}
		$total = 0.0;
		foreach (array('2060', '2061', '2062', '2063') as $f) {
			$total += isset($doc[$f]) && is_numeric($doc[$f]) ? (float) $doc[$f] : 0.0;
		}
		$sport = (isset($doc['2066']) ? (float) $doc['2066'] : 0) + (isset($doc['2067']) ? (float) $doc['2067'] : 0);
		if ($sport - $total > 0.004) {
			$errors[] = '2066 + 2067 must not exceed the total';
		}
		if (isset($doc['2031']) && $doc['2031'] === '1' && (!isset($doc['2065']) || abs((float) $doc['2065']) > 0.004)) {
			$errors[] = '2031 (nil) requires 2065 = 0';
		}
		if (isset($doc['2068'])) {
			$errors[] = '2068 is reserved to the FPS Justice';
		}
		if ($total < 0.005 && !isset($doc['2065'])) {
			$errors[] = 'the form has no amount';
		}
		return $errors;
	}

	/**
	 * Recursive validation.
	 *
	 * @param mixed                $value  Value
	 * @param array<string,mixed>  $schema Sub-schema
	 * @param array<string,mixed>  $root   Root schema ($defs)
	 * @param string               $path   Path for messages
	 * @param string[]             $errors Errors (by reference)
	 * @return void
	 */
	private function validate($value, array $schema, array $root, $path, array &$errors)
	{
		$label = ($path === '' ? '(document)' : $path);
		if (isset($schema['$ref'])) {
			$ref = (string) $schema['$ref'];
			if (strpos($ref, '#/$defs/') === 0 && isset($root['$defs'][substr($ref, 8)])) {
				$this->validate($value, $root['$defs'][substr($ref, 8)], $root, $path, $errors);
			} else {
				$errors[] = $label . ': unsupported reference ' . $ref;
			}
			return;
		}
		if (isset($schema['type']) && !self::hasType($value, $schema['type'])) {
			$errors[] = $label . ': must be of type ' . (is_array($schema['type']) ? implode('|', $schema['type']) : $schema['type']);
			return;
		}
		if (array_key_exists('const', $schema) && $value !== $schema['const']) {
			$errors[] = $label . ': must be ' . json_encode($schema['const']);
		}
		if (isset($schema['enum']) && !in_array($value, (array) $schema['enum'], true)) {
			$errors[] = $label . ': must be one of ' . json_encode($schema['enum']);
		}
		if (isset($schema['oneOf'])) {
			$matches = 0;
			foreach ((array) $schema['oneOf'] as $sub) {
				$e = array();
				$this->validate($value, (array) $sub, $root, $path, $e);
				if (empty($e)) {
					$matches++;
				}
			}
			if ($matches !== 1) {
				$errors[] = $label . ': value not allowed';
			}
		}
		if (is_string($value)) {
			$len = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
			if (isset($schema['minLength']) && $len < (int) $schema['minLength']) {
				$errors[] = $label . ': too short (min ' . $schema['minLength'] . ')';
			}
			if (isset($schema['maxLength']) && $len > (int) $schema['maxLength']) {
				$errors[] = $label . ': too long (max ' . $schema['maxLength'] . ')';
			}
			if (isset($schema['pattern']) && !preg_match('/' . str_replace('/', '\\/', (string) $schema['pattern']) . '/u', $value)) {
				$errors[] = $label . ': invalid format';
			}
			if (($schema['format'] ?? '') === 'date' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
				$errors[] = $label . ': invalid date';
			}
		}
		if ((is_int($value) || is_float($value))) {
			if (isset($schema['minimum']) && $value < $schema['minimum']) {
				$errors[] = $label . ': must be >= ' . $schema['minimum'];
			}
			if (isset($schema['maximum']) && $value > $schema['maximum']) {
				$errors[] = $label . ': must be <= ' . $schema['maximum'];
			}
			if (isset($schema['multipleOf']) && (float) $schema['multipleOf'] > 0) {
				$q = (float) $value / (float) $schema['multipleOf'];
				if (abs($q - round($q)) > 1e-6) {
					$errors[] = $label . ': must be a multiple of ' . $schema['multipleOf'];
				}
			}
		}
		$isObject = is_array($value) && (self::isAssoc($value) || (empty($value) && ($schema['type'] ?? '') === 'object'));
		if ($isObject) {
			foreach ((array) ($schema['required'] ?? array()) as $req) {
				if (!array_key_exists($req, $value)) {
					$errors[] = ($path === '' ? '' : $path . '.') . $req . ': required';
				}
			}
			if (isset($schema['minProperties']) && count($value) < (int) $schema['minProperties']) {
				$errors[] = $label . ': at least ' . $schema['minProperties'] . ' property(ies) expected';
			}
			$props = (array) ($schema['properties'] ?? array());
			foreach ($value as $k => $v) {
				$k = (string) $k;
				$sub = ($path === '' ? '' : $path . '.') . $k;
				if (isset($props[$k])) {
					if (!empty($props[$k]['readOnly'])) {
						$errors[] = $sub . ': read-only zone, computed by the FPS';
					}
					$this->validate($v, (array) $props[$k], $root, $sub, $errors);
				} elseif (isset($schema['additionalProperties']) && $schema['additionalProperties'] === false) {
					$errors[] = $sub . ': unknown property';
				}
			}
		}
		if (is_array($value) && !$isObject) {
			if (isset($schema['minItems']) && count($value) < (int) $schema['minItems']) {
				$errors[] = $label . ': at least ' . $schema['minItems'] . ' item(s)';
			}
			if (isset($schema['maxItems']) && count($value) > (int) $schema['maxItems']) {
				$errors[] = $label . ': at most ' . $schema['maxItems'] . ' item(s)';
			}
			if (isset($schema['items']) && is_array($schema['items'])) {
				foreach ($value as $i => $item) {
					$this->validate($item, $schema['items'], $root, $path . '[' . $i . ']', $errors);
				}
			}
		}
	}

	/**
	 * JSON type check (PHP arrays: list = array, map = object; an empty array counts as both).
	 *
	 * @param mixed           $value Value
	 * @param string|string[] $type  JSON type(s)
	 * @return bool
	 */
	private static function hasType($value, $type)
	{
		foreach ((array) $type as $t) {
			switch ($t) {
				case 'string':
					if (is_string($value)) {
						return true;
					}
					break;
				case 'number':
					if (is_int($value) || is_float($value)) {
						return true;
					}
					break;
				case 'integer':
					if (is_int($value) || (is_float($value) && floor($value) == $value)) {
						return true;
					}
					break;
				case 'boolean':
					if (is_bool($value)) {
						return true;
					}
					break;
				case 'object':
					if (is_array($value) && (empty($value) || self::isAssoc($value))) {
						return true;
					}
					break;
				case 'array':
					if (is_array($value) && !self::isAssoc($value)) {
						return true;
					}
					break;
				case 'null':
					if ($value === null) {
						return true;
					}
					break;
			}
		}
		return false;
	}

	/**
	 * @param array<mixed> $a Array
	 * @return bool True when the array is a JSON object
	 */
	private static function isAssoc(array $a)
	{
		if (empty($a)) {
			return false;
		}
		return array_keys($a) !== range(0, count($a) - 1);
	}
}
