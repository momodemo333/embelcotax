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
 * \file    class/embelcotaxbeneficiary.class.php
 * \ingroup embelcotax
 * \brief   Belcotax data of a supplier (beneficiary of 281.50 forms),
 *          stored in llx_embelcotax_beneficiary, with defaults taken from
 *          the third party (name, address, VAT number, type).
 */

dol_include_once('/embelcotax/class/embelcotaxidentifiers.class.php');

class EmbelcotaxBeneficiary
{
	const SUBJECT_UNDECIDED = '';
	const SUBJECT_YES = 'yes';
	const SUBJECT_NO = 'no';

	/** @var DoliDB */
	public $db;

	/** @var int */
	public $id = 0;

	/** @var int */
	public $fk_soc = 0;

	/** @var string '', yes, no */
	public $subject = '';

	/** @var string '', person, organisation ('' = derived from the third party) */
	public $kind = '';

	/** @var string a, b, c, d or '' */
	public $rubric = '';

	/** @var int */
	public $only_mapped = 0;

	/** @var string */
	public $ssin = '';

	/** @var string */
	public $cbe = '';

	/** @var string */
	public $tin = '';

	/** @var string */
	public $firstname = '';

	/** @var string */
	public $lastname = '';

	/** @var string */
	public $street = '';

	/** @var string */
	public $house_number = '';

	/** @var string */
	public $box = '';

	/** @var string */
	public $profession = '';

	/** @var string */
	public $nature_c = '';

	/** @var string */
	public $note = '';

	/** @var string */
	public $error = '';

	/** Editable fields */
	const FIELDS = array('subject', 'kind', 'rubric', 'only_mapped', 'ssin', 'cbe', 'tin', 'firstname', 'lastname', 'street', 'house_number', 'box', 'profession', 'nature_c', 'note');

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Load the data of a third party (empty object when none yet).
	 *
	 * @param int $socid Third party id
	 * @return int 1 found, 0 not found, -1 error
	 */
	public function fetchBySoc($socid)
	{
		global $conf;
		$this->fk_soc = (int) $socid;
		$sql = "SELECT rowid, " . implode(', ', self::FIELDS) . " FROM " . MAIN_DB_PREFIX . "embelcotax_beneficiary";
		$sql .= " WHERE fk_soc = " . (int) $socid . " AND entity = " . (int) $conf->entity;
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return 0;
		}
		$this->id = (int) $obj->rowid;
		foreach (self::FIELDS as $f) {
			$this->$f = ($f === 'only_mapped') ? (int) $obj->$f : (string) $obj->$f;
		}
		return 1;
	}

	/**
	 * Insert or update.
	 *
	 * @param User $user User
	 * @return int >0 OK, <0 KO
	 */
	public function save($user)
	{
		global $conf;
		$this->ssin = EmbelcotaxIdentifiers::digits($this->ssin);
		$this->cbe = EmbelcotaxIdentifiers::normalizeCbe($this->cbe) ?: trim((string) $this->cbe);
		$this->tin = EmbelcotaxIdentifiers::normalizeTin($this->tin);
		if (!in_array($this->subject, array('', 'yes', 'no'), true)) {
			$this->subject = '';
		}
		if (!in_array($this->kind, array('', 'person', 'organisation'), true)) {
			$this->kind = '';
		}
		if (!in_array($this->rubric, array('', 'a', 'b', 'c', 'd'), true)) {
			$this->rubric = '';
		}
		$now = $this->db->idate(dol_now());
		$set = array();
		foreach (self::FIELDS as $f) {
			$set[$f] = ($f === 'only_mapped') ? (string) (int) $this->$f : "'" . $this->db->escape((string) $this->$f) . "'";
		}
		if ($this->id > 0) {
			$parts = array();
			foreach ($set as $f => $v) {
				$parts[] = $f . " = " . $v;
			}
			$sql = "UPDATE " . MAIN_DB_PREFIX . "embelcotax_beneficiary SET " . implode(', ', $parts) . ", fk_user_modif = " . (int) $user->id;
			$sql .= " WHERE rowid = " . (int) $this->id;
		} else {
			$sql = "INSERT INTO " . MAIN_DB_PREFIX . "embelcotax_beneficiary (entity, fk_soc, " . implode(', ', array_keys($set)) . ", date_creation, fk_user_creat)";
			$sql .= " VALUES (" . (int) $conf->entity . ", " . (int) $this->fk_soc . ", " . implode(', ', $set) . ", '" . $now . "', " . (int) $user->id . ")";
		}
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		if ($this->id <= 0) {
			$this->id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'embelcotax_beneficiary');
		}
		return 1;
	}

	/**
	 * Set the "subject to 281.50" decision of several third parties.
	 *
	 * @param DoliDB $db      Database handler
	 * @param int[]  $socids  Third parties
	 * @param string $subject yes, no or ''
	 * @param User   $user    User
	 * @return int Number of third parties updated, <0 on error
	 */
	public static function setSubject($db, array $socids, $subject, $user)
	{
		$n = 0;
		foreach ($socids as $socid) {
			$b = new self($db);
			if ($b->fetchBySoc((int) $socid) < 0) {
				return -1;
			}
			$b->subject = $subject;
			if ($b->save($user) < 0) {
				return -1;
			}
			$n++;
		}
		return $n;
	}

	/**
	 * Kind derived from the third party when not set: "private individual"
	 * type => person, otherwise organisation.
	 *
	 * @param Societe $soc Third party
	 * @return string
	 */
	public function effectiveKind($soc)
	{
		if ($this->kind !== '') {
			return $this->kind;
		}
		return (is_object($soc) && (string) $soc->typent_code === 'TE_PRIVATE') ? 'person' : 'organisation';
	}

	/**
	 * Entity data used by the checks and the Belcotax file: stored values,
	 * completed with the third party card.
	 *
	 * @param Societe $soc Third party
	 * @return array<string,string>
	 */
	public function toEntityData($soc)
	{
		$country = is_object($soc) ? (string) $soc->country_code : '';
		$cbe = $this->cbe;
		if ($cbe === '' && is_object($soc)) {
			$cbe = EmbelcotaxIdentifiers::cbeFromVat((string) $soc->tva_intra);
			if ($cbe === '' && $country === 'BE') {
				$cbe = EmbelcotaxIdentifiers::normalizeCbe((string) $soc->idprof1);
			}
		}
		$address = is_object($soc) ? trim(preg_replace('/\s*[\r\n]+\s*/', ', ', (string) $soc->address)) : '';
		return array(
			'kind' => $this->effectiveKind($soc),
			'name' => is_object($soc) ? (string) $soc->name : '',
			'firstname' => $this->firstname,
			'lastname' => $this->lastname,
			'ssin' => $this->ssin,
			'cbe' => $cbe,
			'vat' => is_object($soc) ? (string) $soc->tva_intra : '',
			'tin' => $this->tin,
			'street' => $this->street !== '' ? $this->street : $address,
			'number' => $this->house_number,
			'box' => $this->box,
			'zip' => is_object($soc) ? (string) $soc->zip : '',
			'town' => is_object($soc) ? (string) $soc->town : '',
			'country_iso' => $country,
			'profession' => $this->profession,
			'nature_c' => $this->nature_c,
			'country_overrides' => getDolGlobalString('EMBELCOTAX_COUNTRY_OVERRIDES'),
		);
	}
}
