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
 * \file    class/embelcotaxjsonl.class.php
 * \ingroup embelcotax
 * \brief   Builds the Belcotax-on-web 2.0 documents (JSON Lines) of the
 *          281.50 forms: contact, debtor and beneficiary resources, forms,
 *          deletion lines. Pure logic, no database.
 *
 * Format (FPS Finance, Belcotax-on-web 2.0, income year 2026): one JSON
 * document per line; forms reference resources by their key "k"; a key is
 * unique in the file and, per sender, across years; sending a document again
 * with the same key replaces it; "urn:f:x:1" deletes a form.
 */

dol_include_once('/embelcotax/class/embelcotaxidentifiers.class.php');
dol_include_once('/embelcotax/class/embelcotaxcountry.class.php');
dol_include_once('/embelcotax/class/embelcotaxaggregator.class.php');

class EmbelcotaxJsonl
{
	const SCHEMA_CONTACT = 'urn:r:d:c:1';
	const SCHEMA_ORGANISATION = 'urn:r:d:o:1';
	const SCHEMA_PERSON = 'urn:r:d:p:1';
	const SCHEMA_DELETE_FICHE = 'urn:f:x:1';
	const SCHEMA_DELETE_RESOURCE = 'urn:r:x:1';

	/** Default schema of the 281.50 form; {YEAR} is replaced by the income year. */
	const DEFAULT_FICHE_SCHEMA = 'urn:f:d:{YEAR}:50:2';

	/** Field number of each rubric. */
	const RUBRIC_FIELDS = array('a' => '2060', 'b' => '2061', 'c' => '2062', 'd' => '2063');

	/** @var string Key prefix */
	private $prefix;

	/** @var int Income year */
	private $year;

	/** @var string Schema of the form */
	private $ficheSchema;

	/** @var string Language of organisation names (fr, nl, de) */
	private $nameLang;

	/** @var string Country code overrides */
	private $countryOverrides;

	/**
	 * @param string $prefix           Key prefix (e.g. "EBT-0123456789")
	 * @param int    $year             Income year
	 * @param string $ficheSchema      Schema id template of the form
	 * @param string $nameLang         fr, nl or de
	 * @param string $countryOverrides Country code overrides
	 */
	public function __construct($prefix, $year, $ficheSchema = self::DEFAULT_FICHE_SCHEMA, $nameLang = 'fr', $countryOverrides = '')
	{
		$this->prefix = self::sanitizeKeyPart($prefix);
		$this->year = (int) $year;
		$this->ficheSchema = str_replace('{YEAR}', (string) $this->year, $ficheSchema !== '' ? $ficheSchema : self::DEFAULT_FICHE_SCHEMA);
		$this->nameLang = in_array($nameLang, array('fr', 'nl', 'de'), true) ? $nameLang : 'fr';
		$this->countryOverrides = (string) $countryOverrides;
	}

	/**
	 * @return string Schema id of the form for this year
	 */
	public function getFicheSchema()
	{
		return $this->ficheSchema;
	}

	/**
	 * Keep characters that are safe in a key.
	 *
	 * @param string $s Part of a key
	 * @return string
	 */
	public static function sanitizeKeyPart($s)
	{
		return substr(preg_replace('/[^A-Za-z0-9._\-]+/', '', (string) $s), 0, 120);
	}

	/** @return string */
	public function contactKey()
	{
		return $this->prefix . '-' . $this->year . '-C';
	}

	/** @return string */
	public function debtorKey()
	{
		return $this->prefix . '-' . $this->year . '-D';
	}

	/**
	 * @param int $socid Third party id
	 * @return string
	 */
	public function beneficiaryKey($socid)
	{
		return $this->prefix . '-' . $this->year . '-B' . (int) $socid;
	}

	/**
	 * @param int $socid Third party id
	 * @return string
	 */
	public function ficheKey($socid)
	{
		return $this->prefix . '-' . $this->year . '-F50-' . (int) $socid;
	}

	/**
	 * Cut a string to the maximum length of a zone.
	 *
	 * @param string|null $s   Value
	 * @param int         $max Max length
	 * @return string
	 */
	public static function cut($s, $max)
	{
		$s = trim(preg_replace('/\s+/u', ' ', (string) $s));
		return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
	}

	/**
	 * Address object, or null when nothing is known.
	 *
	 * @param array<string,mixed> $p street, number, box, zip, town, country_iso
	 * @return array<string,string>|null
	 */
	public function address(array $p)
	{
		$a = array();
		foreach (array('s' => array('street', 100), 'n' => array('number', 20), 'b' => array('box', 100), 'p' => array('zip', 50), 'c' => array('town', 100)) as $k => $def) {
			$v = self::cut($p[$def[0]] ?? '', $def[1]);
			if ($v !== '') {
				$a[$k] = $v;
			}
		}
		$l = EmbelcotaxCountry::insCode((string) ($p['country_iso'] ?? ''), $this->countryOverrides);
		if (empty($a) && $l === '') {
			return null;
		}
		$a['l'] = $l;
		return $a;
	}

	/**
	 * Contact resource (sender's contact person).
	 *
	 * @param array<string,mixed> $c firstname, lastname, email, lang, phone_mobile, phone_fixed
	 * @return array<string,mixed>
	 */
	public function contactDocument(array $c)
	{
		$doc = array('$s' => self::SCHEMA_CONTACT, 'k' => $this->contactKey());
		if (trim((string) ($c['firstname'] ?? '')) !== '') {
			$doc['fn'] = array(self::cut($c['firstname'], 50));
		}
		if (trim((string) ($c['lastname'] ?? '')) !== '') {
			$doc['ln'] = array(self::cut($c['lastname'], 50));
		}
		$doc['e'] = trim((string) ($c['email'] ?? ''));
		$p = array();
		$m = EmbelcotaxIdentifiers::phoneE164($c['phone_mobile'] ?? '');
		$l = EmbelcotaxIdentifiers::phoneE164($c['phone_fixed'] ?? '');
		if ($m !== '') {
			$p['m'] = $m;
		}
		if ($l !== '') {
			$p['l'] = $l;
		}
		if (!empty($p)) {
			$doc['p'] = $p;
		}
		$doc['l'] = in_array($c['lang'] ?? '', array('fr', 'nl', 'de'), true) ? $c['lang'] : 'fr';
		return $doc;
	}

	/**
	 * Organisation or person resource of a debtor or beneficiary.
	 *
	 * @param string              $key Resource key
	 * @param array<string,mixed> $e   kind (organisation|person), name, firstname, lastname, ssin, cbe, vat, tin, address fields
	 * @return array<string,mixed>
	 */
	public function entityDocument($key, array $e)
	{
		$isPerson = (($e['kind'] ?? '') === 'person');
		$doc = array('$s' => $isPerson ? self::SCHEMA_PERSON : self::SCHEMA_ORGANISATION, 'k' => $key);
		$i = array();
		$cbe = EmbelcotaxIdentifiers::normalizeCbe($e['cbe'] ?? '');
		if ($isPerson) {
			$ssin = EmbelcotaxIdentifiers::digits($e['ssin'] ?? '');
			if ($ssin !== '') {
				$i['ssin'] = $ssin;
			}
			if ($cbe !== '') {
				$i['cbein'] = $cbe;
			}
		} else {
			if ($cbe !== '') {
				$i['cbein'] = $cbe;
			}
			$vat = EmbelcotaxIdentifiers::normalizeVat($e['vat'] ?? '', (string) ($e['country_iso'] ?? ''));
			// The Belgian VAT number repeats the BCE number: only sent for foreign organisations.
			if ($vat !== '' && strpos($vat, 'BE') !== 0) {
				$i['vat'] = $vat;
			}
		}
		$tin = EmbelcotaxIdentifiers::normalizeTin($e['tin'] ?? '');
		if ($tin !== '') {
			$i['tin'] = $tin;
		}
		if (!empty($i)) {
			$doc['i'] = $i;
		}
		if ($isPerson) {
			if (trim((string) ($e['firstname'] ?? '')) !== '') {
				$doc['fn'] = array(self::cut($e['firstname'], 50));
			}
			$ln = trim((string) ($e['lastname'] ?? '')) !== '' ? $e['lastname'] : ($e['name'] ?? '');
			if (trim((string) $ln) !== '') {
				$doc['ln'] = array(self::cut($ln, 50));
			}
		} else {
			$doc['n'] = array($this->nameLang => self::cut($e['name'] ?? '', 255));
		}
		$a = $this->address($e);
		if ($a !== null) {
			$doc['a'] = $a;
		}
		return $doc;
	}

	/**
	 * 281.50 form.
	 *
	 * @param array<string,mixed> $f socid, seq, amounts[a..d], paid, nature_c, profession, comment, replace (bool)
	 * @return array<string,mixed>
	 */
	public function ficheDocument(array $f)
	{
		$socid = (int) $f['socid'];
		$doc = array(
			'$s' => $this->ficheSchema,
			'k' => !empty($f['key']) ? (string) $f['key'] : $this->ficheKey($socid),
			'd' => $this->debtorKey(),
			'b' => !empty($f['beneficiary_key']) ? (string) $f['beneficiary_key'] : $this->beneficiaryKey($socid),
			'c' => $this->contactKey(),
		);
		if (isset($f['seq']) && (string) $f['seq'] !== '') {
			$doc['2010'] = self::cut((string) $f['seq'], 20);
		}
		$amounts = (array) ($f['amounts'] ?? array());
		foreach (self::RUBRIC_FIELDS as $rubric => $field) {
			$v = round((float) ($amounts[$rubric] ?? 0), 2);
			if ($v > 0) {
				$doc[$field] = $v;
			}
		}
		$total = EmbelcotaxAggregator::total($amounts);
		$paid = round(max(0.0, (float) ($f['paid'] ?? $total)), 2);
		if (abs($paid - $total) >= 0.005) {
			$doc['2065'] = $paid;
			if ($paid < 0.005) {
				$doc['2031'] = '1';
			}
		}
		if (!empty($doc['2062']) && trim((string) ($f['nature_c'] ?? '')) !== '') {
			$doc['2103'] = self::cut($f['nature_c'], 255);
		}
		if (trim((string) ($f['profession'] ?? '')) !== '') {
			$doc['2107'] = self::cut($f['profession'], 255);
		}
		if (trim((string) ($f['comment'] ?? '')) !== '') {
			$doc['2099'] = self::cut($f['comment'], 255);
		}
		if (!empty($f['replace'])) {
			$doc['2205'] = '3';
		}
		return $doc;
	}

	/**
	 * Deletion line of a form.
	 *
	 * @param string $key Key of the form
	 * @return array<string,string>
	 */
	public static function deleteFicheDocument($key)
	{
		return array('$s' => self::SCHEMA_DELETE_FICHE, 'k' => (string) $key);
	}

	/**
	 * Serialise documents as JSON Lines (UTF-8, one document per line, LF).
	 *
	 * @param array<int,array<string,mixed>> $documents Documents
	 * @return string
	 */
	public static function encode(array $documents)
	{
		$old = ini_get('serialize_precision');
		ini_set('serialize_precision', '-1');
		$out = '';
		foreach ($documents as $doc) {
			$json = json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
			if ($json === false) {
				ini_set('serialize_precision', (string) $old);
				throw new RuntimeException('JSON encoding failed: ' . json_last_error_msg());
			}
			$out .= $json . "\n";
		}
		ini_set('serialize_precision', (string) $old);
		return $out;
	}

	/**
	 * Parse a JSON Lines string.
	 *
	 * @param string $content File content
	 * @return array<int,mixed> line number (1-based) => decoded document (null when invalid JSON)
	 */
	public static function decode($content)
	{
		$out = array();
		$n = 0;
		foreach (preg_split('/\r?\n/', (string) $content) as $line) {
			$n++;
			if (trim($line) === '') {
				continue;
			}
			$doc = json_decode($line, true);
			$out[$n] = is_array($doc) ? $doc : null;
		}
		return $out;
	}
}
