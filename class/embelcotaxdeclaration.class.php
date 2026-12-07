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
 * \file    class/embelcotaxdeclaration.class.php
 * \ingroup embelcotax
 * \brief   Yearly 281.50 declaration: forms per beneficiary, computation from
 *          supplier invoices, traced manual adjustments, validation (frozen
 *          snapshot + Belcotax file), sending and corrective files.
 *
 * Life cycle: draft (0) → validated (1, frozen, file produced) → sent (2,
 * reference of the Belcotax-on-web sending recorded). A validated or sent
 * declaration can be reopened; the next validation then also produces a
 * corrective file holding only the forms that changed since the last sending
 * (same key = replacement) and deletion lines for forms no longer included.
 */

dol_include_once('/embelcotax/class/embelcotaxaggregator.class.php');
dol_include_once('/embelcotax/class/embelcotaxjsonl.class.php');
dol_include_once('/embelcotax/class/embelcotaxchecker.class.php');
dol_include_once('/embelcotax/class/embelcotaxschemavalidator.class.php');
dol_include_once('/embelcotax/class/embelcotaxrepository.class.php');
dol_include_once('/embelcotax/class/embelcotaxbeneficiary.class.php');
dol_include_once('/embelcotax/lib/embelcotax.lib.php');

class EmbelcotaxDeclaration
{
	const STATUS_DRAFT = 0;
	const STATUS_VALIDATED = 1;
	const STATUS_SENT = 2;

	const AMOUNT_FIELDS = array('a', 'b', 'c', 'd');

	/** @var DoliDB */
	public $db;

	/** @var int */
	public $id = 0;

	/** @var int */
	public $entity = 1;

	/** @var int */
	public $year = 0;

	/** @var int */
	public $status = 0;

	/** @var int|string */
	public $date_compute;

	/** @var int|string */
	public $date_valid;

	/** @var int|string */
	public $date_sent;

	/** @var string */
	public $sent_ref = '';

	/** @var int */
	public $nb_sent = 0;

	/** @var string */
	public $file_name = '';

	/** @var string */
	public $file_hash = '';

	/** @var string */
	public $file_corrective = '';

	/** @var string */
	public $file_corrective_hash = '';

	/** @var int */
	public $nb_fiches = 0;

	/** @var float */
	public $total = 0.0;

	/** @var string */
	public $note = '';

	/** @var string */
	public $error = '';

	/** @var string[] */
	public $errors = array();

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;
		$this->db = $db;
		$this->entity = (int) $conf->entity;
	}

	/**
	 * @param int $id  Id
	 * @param int $year Year (when $id = 0)
	 * @return int 1 found, 0 not found, -1 error
	 */
	public function fetch($id, $year = 0)
	{
		$sql = "SELECT rowid, entity, year, status, date_compute, date_valid, date_sent, sent_ref, nb_sent, file_name, file_hash, file_corrective, file_corrective_hash, nb_fiches, total, note";
		$sql .= " FROM " . MAIN_DB_PREFIX . "embelcotax_declaration WHERE entity = " . (int) $this->entity;
		$sql .= $id > 0 ? " AND rowid = " . (int) $id : " AND year = " . (int) $year;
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
		$this->year = (int) $obj->year;
		$this->status = (int) $obj->status;
		$this->date_compute = $this->db->jdate($obj->date_compute);
		$this->date_valid = $this->db->jdate($obj->date_valid);
		$this->date_sent = $this->db->jdate($obj->date_sent);
		$this->sent_ref = (string) $obj->sent_ref;
		$this->nb_sent = (int) $obj->nb_sent;
		$this->file_name = (string) $obj->file_name;
		$this->file_hash = (string) $obj->file_hash;
		$this->file_corrective = (string) $obj->file_corrective;
		$this->file_corrective_hash = (string) $obj->file_corrective_hash;
		$this->nb_fiches = (int) $obj->nb_fiches;
		$this->total = (float) $obj->total;
		$this->note = (string) $obj->note;
		return 1;
	}

	/**
	 * Create the declaration of a year.
	 *
	 * @param User $user User
	 * @param int  $year Year
	 * @return int Id, <0 on error
	 */
	public function create($user, $year)
	{
		$this->year = (int) $year;
		embelcotaxFreezeKeyPrefix($this->db);
		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "embelcotax_declaration (entity, year, status, date_creation, fk_user_creat)";
		$sql .= " VALUES (" . (int) $this->entity . ", " . (int) $this->year . ", 0, '" . $this->db->idate(dol_now()) . "', " . (int) $user->id . ")";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$this->id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'embelcotax_declaration');
		$this->status = self::STATUS_DRAFT;
		$this->log($user, 'create', '');
		return $this->id;
	}

	/**
	 * Write an entry in the audit trail.
	 *
	 * @param User     $user    User
	 * @param string   $action  Action code
	 * @param string   $message Message
	 * @param int|null $ficheId Form
	 * @return bool
	 */
	public function log($user, $action, $message, $ficheId = null)
	{
		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "embelcotax_log (entity, fk_declaration, fk_fiche, action, message, fk_user, datec) VALUES (";
		$sql .= (int) $this->entity . ", " . (int) $this->id . ", " . ($ficheId ? (int) $ficheId : "NULL") . ", '" . $this->db->escape($action) . "', '" . $this->db->escape($message) . "', " . (is_object($user) ? (int) $user->id : 0) . ", '" . $this->db->idate(dol_now()) . "')";
		return (bool) $this->db->query($sql);
	}

	/**
	 * Audit trail.
	 *
	 * @param int|null $ficheId Only this form
	 * @return array<int,object>
	 */
	public function getLogs($ficheId = null)
	{
		$sql = "SELECT l.rowid, l.fk_fiche, l.action, l.message, l.datec, l.fk_user, u.login FROM " . MAIN_DB_PREFIX . "embelcotax_log as l";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "user as u ON u.rowid = l.fk_user";
		$sql .= " WHERE l.fk_declaration = " . (int) $this->id;
		if ($ficheId) {
			$sql .= " AND l.fk_fiche = " . (int) $ficheId;
		}
		$sql .= " ORDER BY l.datec DESC, l.rowid DESC";
		$out = array();
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$obj->datec = $this->db->jdate($obj->datec);
				$out[] = $obj;
			}
		}
		return $out;
	}

	/**
	 * Forms of the declaration.
	 *
	 * @param bool $onlyIncluded Only forms included in the file
	 * @return array<int,array<string,mixed>> fiche id => row
	 */
	public function getFiches($onlyIncluded = false)
	{
		$sql = "SELECT fi.*, s.nom as soc_name FROM " . MAIN_DB_PREFIX . "embelcotax_fiche as fi";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "societe as s ON s.rowid = fi.fk_soc";
		$sql .= " WHERE fi.fk_declaration = " . (int) $this->id;
		if ($onlyIncluded) {
			$sql .= " AND fi.included = 1";
		}
		$sql .= " ORDER BY fi.included DESC, fi.seq ASC, s.nom ASC";
		$out = array();
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($row = $this->db->fetch_array($resql)) {
				$row['alerts'] = (array) json_decode((string) $row['alerts'], true);
				$row['anomalies'] = (array) json_decode((string) $row['anomalies'], true);
				$row['amounts'] = array();
				foreach (self::AMOUNT_FIELDS as $f) {
					$row['amounts'][$f] = round((float) $row['amount_' . $f], 2);
				}
				$row['total'] = EmbelcotaxAggregator::total($row['amounts']);
				$out[(int) $row['rowid']] = $row;
			}
		}
		return $out;
	}

	/**
	 * One form.
	 *
	 * @param int $ficheId Form id
	 * @return array<string,mixed>|null
	 */
	public function getFiche($ficheId)
	{
		$all = $this->getFiches();
		return $all[(int) $ficheId] ?? null;
	}

	/**
	 * Third party (fetched once per request).
	 *
	 * @param int $socid Id
	 * @return Societe|null
	 */
	public function getSoc($socid)
	{
		static $cache = array();
		if (!isset($cache[$socid])) {
			require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
			$s = new Societe($this->db);
			$cache[$socid] = ($s->fetch((int) $socid) > 0) ? $s : null;
		}
		return $cache[$socid];
	}

	/**
	 * Entity data of the beneficiary of a form: frozen snapshot once the
	 * declaration is validated, live data otherwise.
	 *
	 * @param array<string,mixed> $fiche Form row
	 * @param bool                $live  Force live data
	 * @return array<string,string>
	 */
	public function beneficiaryData(array $fiche, $live = false)
	{
		if (!$live && $this->status >= self::STATUS_VALIDATED && !empty($fiche['snapshot'])) {
			$snap = json_decode((string) $fiche['snapshot'], true);
			if (is_array($snap)) {
				return $snap;
			}
		}
		$b = new EmbelcotaxBeneficiary($this->db);
		$b->fetchBySoc((int) $fiche['fk_soc']);
		return $b->toEntityData($this->getSoc((int) $fiche['fk_soc']));
	}

	/**
	 * Aggregator configured from the setup.
	 *
	 * @param EmbelcotaxRepository $repo Repository
	 * @return EmbelcotaxAggregator|null Null on SQL error
	 */
	private function makeAggregator($repo)
	{
		$rules = $repo->getRules();
		if ($rules === null) {
			return null;
		}
		return new EmbelcotaxAggregator($rules['account'], $rules['category'], getDolGlobalInt('EMBELCOTAX_ONLY_MAPPED') > 0, (float) getDolGlobalString('EMBELCOTAX_THRESHOLD', '250'));
	}

	/**
	 * Is the form included in the file?
	 *
	 * @param string $mode  auto, force, exclude
	 * @param float  $total Total of the form
	 * @return int
	 */
	public static function isIncluded($mode, $total)
	{
		if ($mode === 'force') {
			return $total > 0 ? 1 : 0;
		}
		if ($mode === 'exclude') {
			return 0;
		}
		return $total > (float) getDolGlobalString('EMBELCOTAX_THRESHOLD', '250') ? 1 : 0;
	}

	/**
	 * (Re)compute the forms of a draft declaration from the supplier
	 * invoices. Manually adjusted forms keep their amounts (the computed
	 * amounts are refreshed next to them).
	 *
	 * @param User $user User
	 * @return int >=0 number of forms, <0 on error
	 */
	public function compute($user)
	{
		if ($this->status !== self::STATUS_DRAFT) {
			$this->error = 'EBTErrorNotDraft';
			return -1;
		}
		// Any read error stops the computation: computing on partial data would
		// reset forms (and later delete forms already filed) or mark them nil.
		$repo = new EmbelcotaxRepository($this->db, $this->entity);
		$beneficiaries = $repo->getSubjectBeneficiaries();
		$data = ($beneficiaries === null) ? null : $repo->loadYearData($this->year, array_keys($beneficiaries));
		$aggregator = ($data === null) ? null : $this->makeAggregator($repo);
		if ($aggregator === null) {
			$this->error = 'EBTErrorDatabase';
			$this->errors = array($repo->error);
			return -1;
		}
		$results = $aggregator->compute($beneficiaries, $data['lines'], $data['invoices'], $data['payments']);

		$existing = array();
		foreach ($this->getFiches() as $f) {
			$existing[(int) $f['fk_soc']] = $f;
		}
		$maxSeq = 0;
		foreach ($existing as $f) {
			$maxSeq = max($maxSeq, (int) $f['seq']);
		}
		$jsonl = new EmbelcotaxJsonl(embelcotaxGetKeyPrefix(), $this->year);

		$this->db->begin();
		$socids = array_unique(array_merge(array_keys($results), array_keys($existing)));
		sort($socids);
		foreach ($socids as $socid) {
			$r = $results[$socid] ?? EmbelcotaxAggregator::emptyResult();
			if (!isset($beneficiaries[$socid])) {
				// No longer subject to 281.50: amounts reset, form kept for history.
				$r = EmbelcotaxAggregator::emptyResult();
				$r['alerts'][] = 'NotSubjectAnymore';
			}
			$lines = array();
			foreach ($r['lines'] as $l) {
				$lines[] = array('i' => $l['invoice_id'], 'r' => $l['invoice_ref'], 't' => $l['invoice_type'], 'd' => $l['datef'], 'l' => dol_trunc($l['label'], 60), 'ru' => $l['rubric'], 'a' => round($l['amount'], 2));
			}
			$set = array(
				'computed_a' => $r['amounts']['a'], 'computed_b' => $r['amounts']['b'], 'computed_c' => $r['amounts']['c'], 'computed_d' => $r['amounts']['d'],
				'computed_paid' => $r['paid'],
			);
			if (isset($existing[$socid])) {
				$f = $existing[$socid];
				$manual = (int) $f['manual'];
				$amounts = $manual ? $f['amounts'] : $r['amounts'];
				$total = EmbelcotaxAggregator::total($amounts);
				$sql = "UPDATE " . MAIN_DB_PREFIX . "embelcotax_fiche SET ";
				foreach ($set as $k => $v) {
					$sql .= $k . " = " . (float) $v . ", ";
				}
				if (!$manual) {
					foreach (self::AMOUNT_FIELDS as $af) {
						$sql .= "amount_" . $af . " = " . (float) $r['amounts'][$af] . ", ";
					}
					$sql .= "amount_paid = " . (float) $r['paid'] . ", ";
				}
				// A third party no longer subject is never in the file, even with manual amounts.
				$sql .= "included = " . (isset($beneficiaries[$socid]) ? self::isIncluded((string) $f['include_mode'], $total) : 0) . ", ";
				$sql .= "alerts = '" . $this->db->escape(json_encode(array_values($r['alerts']))) . "', ";
				$sql .= "lines_json = '" . $this->db->escape(json_encode($lines)) . "'";
				$sql .= " WHERE rowid = " . (int) $f['rowid'];
			} else {
				if (empty($r['lines']) && $r['paid'] <= 0 && !in_array('LinesWithoutRubric', $r['alerts'], true)) {
					continue;
				}
				$maxSeq++;
				$sql = "INSERT INTO " . MAIN_DB_PREFIX . "embelcotax_fiche (entity, fk_declaration, fk_soc, fiche_key, seq, include_mode, included, " . implode(', ', array_keys($set));
				$sql .= ", amount_a, amount_b, amount_c, amount_d, amount_paid, alerts, lines_json) VALUES (";
				$sql .= (int) $this->entity . ", " . (int) $this->id . ", " . (int) $socid . ", '" . $this->db->escape($jsonl->ficheKey($socid)) . "', " . $maxSeq . ", 'auto', " . self::isIncluded('auto', $r['total']) . ", ";
				$sql .= implode(', ', array_map('floatval', $set)) . ", ";
				$sql .= (float) $r['amounts']['a'] . ", " . (float) $r['amounts']['b'] . ", " . (float) $r['amounts']['c'] . ", " . (float) $r['amounts']['d'] . ", " . (float) $r['paid'] . ", ";
				$sql .= "'" . $this->db->escape(json_encode(array_values($r['alerts']))) . "', '" . $this->db->escape(json_encode($lines)) . "')";
			}
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				$this->db->rollback();
				return -1;
			}
		}
		if (!$this->refreshAnomalies() || !$this->updateTotals(true)) {
			$this->error = 'EBTErrorDatabase';
			$this->errors = array($this->db->lasterror());
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		$this->log($user, 'compute', count($results) . ' beneficiaries');
		return count($this->getFiches(true));
	}

	/**
	 * Recompute and store the anomalies of every form (live data).
	 *
	 * @return bool
	 */
	public function refreshAnomalies()
	{
		$ok = true;
		foreach ($this->getFiches() as $f) {
			$data = $this->beneficiaryData($f, true);
			$data['nature_c'] = trim((string) $f['nature_c']) !== '' ? (string) $f['nature_c'] : $data['nature_c'];
			$anomalies = EmbelcotaxChecker::checkBeneficiary($data, $f['amounts']);
			if (in_array('LinesWithoutRubric', $f['alerts'], true)) {
				$anomalies[] = array('code' => 'LinesWithoutRubric', 'level' => EmbelcotaxChecker::ERROR);
			}
			if ((int) $f['included'] && round((float) $f['amount_paid'], 2) > round($f['total'], 2) + 0.004 && $f['total'] > 0) {
				$anomalies[] = array('code' => 'PaidAboveTotal', 'level' => EmbelcotaxChecker::WARNING);
			}
			$ok = (bool) $this->db->query("UPDATE " . MAIN_DB_PREFIX . "embelcotax_fiche SET anomalies = '" . $this->db->escape(json_encode($anomalies)) . "' WHERE rowid = " . (int) $f['rowid']) && $ok;
		}
		return $ok;
	}

	/**
	 * Store the number of included forms and their total.
	 *
	 * @param bool $computed Also set the computation date
	 * @return bool
	 */
	private function updateTotals($computed = false)
	{
		$nb = 0;
		$total = 0.0;
		foreach ($this->getFiches(true) as $f) {
			$nb++;
			$total += $f['total'];
		}
		$this->nb_fiches = $nb;
		$this->total = round($total, 2);
		$sql = "UPDATE " . MAIN_DB_PREFIX . "embelcotax_declaration SET nb_fiches = " . $nb . ", total = " . (float) $this->total;
		if ($computed) {
			$sql .= ", date_compute = '" . $this->db->idate(dol_now()) . "'";
		}
		$sql .= " WHERE rowid = " . (int) $this->id;
		return (bool) $this->db->query($sql);
	}

	/**
	 * Manual adjustment of a form (traced).
	 *
	 * @param User                $user    User
	 * @param int                 $ficheId Form
	 * @param array<string,mixed> $values  a, b, c, d, paid, nature_c, comment, include_mode
	 * @param string              $note    Reason of the adjustment
	 * @return int >0 OK, <0 KO
	 */
	public function adjustFiche($user, $ficheId, array $values, $note)
	{
		if ($this->status !== self::STATUS_DRAFT) {
			$this->error = 'EBTErrorNotDraft';
			return -1;
		}
		$f = $this->getFiche($ficheId);
		if (!$f) {
			$this->error = 'EBTErrorFicheNotFound';
			return -1;
		}
		$new = array();
		$changes = array();
		$amountChanged = false;
		foreach (array('a', 'b', 'c', 'd', 'paid') as $k) {
			if (!array_key_exists($k, $values)) {
				continue;
			}
			$v = round(max(0.0, (float) price2num($values[$k])), 2);
			$old = round((float) $f['amount_' . $k], 2);
			if (abs($v - $old) >= 0.005) {
				$new['amount_' . $k] = $v;
				$changes[] = $k . ': ' . price($old) . ' → ' . price($v);
				$amountChanged = true;
			}
		}
		foreach (array('nature_c', 'comment') as $k) {
			if (array_key_exists($k, $values) && trim((string) $values[$k]) !== trim((string) $f[$k])) {
				$new[$k] = trim((string) $values[$k]);
				$changes[] = $k . ': "' . $f[$k] . '" → "' . $new[$k] . '"';
			}
		}
		$mode = (string) $f['include_mode'];
		if (isset($values['include_mode']) && in_array($values['include_mode'], array('auto', 'force', 'exclude'), true) && $values['include_mode'] !== $mode) {
			$changes[] = 'include: ' . $mode . ' → ' . $values['include_mode'];
			$mode = $values['include_mode'];
			$new['include_mode'] = $mode;
		}
		if (empty($changes)) {
			return 0;
		}
		if ($amountChanged && trim((string) $note) === '') {
			$this->error = 'EBTErrorAdjustNoteRequired';
			return -2;
		}
		$amounts = $f['amounts'];
		foreach (self::AMOUNT_FIELDS as $k) {
			if (isset($new['amount_' . $k])) {
				$amounts[$k] = $new['amount_' . $k];
			}
		}
		$new['included'] = self::isIncluded($mode, EmbelcotaxAggregator::total($amounts));
		if ($amountChanged) {
			$new['manual'] = 1;
		}
		$sql = "UPDATE " . MAIN_DB_PREFIX . "embelcotax_fiche SET ";
		$parts = array();
		foreach ($new as $k => $v) {
			$parts[] = $k . " = " . (is_string($v) ? "'" . $this->db->escape($v) . "'" : (is_float($v) ? (float) $v : (int) $v));
		}
		if (trim((string) $note) !== '') {
			$parts[] = "adjust_note = '" . $this->db->escape(trim((string) $note)) . "'";
		}
		$parts[] = "fk_user_adjust = " . (int) $user->id;
		$parts[] = "date_adjust = '" . $this->db->idate(dol_now()) . "'";
		$sql .= implode(', ', $parts) . " WHERE rowid = " . (int) $ficheId;
		$this->db->begin();
		if (!$this->db->query($sql) || !$this->log($user, 'adjust', implode('; ', $changes) . (trim((string) $note) !== '' ? ' — ' . trim((string) $note) : ''), $ficheId)
			|| !$this->refreshAnomalies() || !$this->updateTotals()) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return 1;
	}

	/**
	 * Drop the manual amounts of a form and return to the computed ones.
	 *
	 * @param User $user    User
	 * @param int  $ficheId Form
	 * @return int
	 */
	public function resetFiche($user, $ficheId)
	{
		if ($this->status !== self::STATUS_DRAFT) {
			$this->error = 'EBTErrorNotDraft';
			return -1;
		}
		$f = $this->getFiche($ficheId);
		if (!$f) {
			return -1;
		}
		$computed = array();
		foreach (self::AMOUNT_FIELDS as $k) {
			$computed[$k] = (float) $f['computed_' . $k];
		}
		$sql = "UPDATE " . MAIN_DB_PREFIX . "embelcotax_fiche SET manual = 0, amount_a = computed_a, amount_b = computed_b, amount_c = computed_c, amount_d = computed_d, amount_paid = computed_paid,";
		$sql .= " included = " . self::isIncluded((string) $f['include_mode'], EmbelcotaxAggregator::total($computed)) . " WHERE rowid = " . (int) $ficheId;
		$this->db->begin();
		if (!$this->db->query($sql) || !$this->log($user, 'reset', '', $ficheId) || !$this->refreshAnomalies() || !$this->updateTotals()) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return 1;
	}

	/**
	 * Blocking problems that prevent the validation.
	 *
	 * @return array<int,array{code:string,level:string,socid?:int}>
	 */
	public function blockingProblems()
	{
		$out = array();
		foreach (EmbelcotaxChecker::checkDebtor(embelcotaxGetDebtor()) as $a) {
			if ($a['level'] === EmbelcotaxChecker::ERROR) {
				$out[] = $a;
			}
		}
		foreach (EmbelcotaxChecker::checkContact(embelcotaxGetContact()) as $a) {
			if ($a['level'] === EmbelcotaxChecker::ERROR) {
				$out[] = $a;
			}
		}
		foreach ($this->getFiches() as $f) {
			foreach ($f['anomalies'] as $a) {
				// Forms out of the file only block for lines that found no rubric.
				if (!(int) $f['included'] && $a['code'] !== 'LinesWithoutRubric') {
					continue;
				}
				if ($a['level'] === EmbelcotaxChecker::ERROR) {
					$a['socid'] = (int) $f['fk_soc'];
					$a['name'] = (string) $f['soc_name'];
					$out[] = $a;
				}
			}
		}
		return $out;
	}

	/**
	 * Build the documents of the file.
	 *
	 * @param array<int,array<string,mixed>> $fiches       Forms to put in the file (included ones)
	 * @param array<int,string>              $deletedKeys  Keys of forms to delete
	 * @return array<int,array<string,mixed>> Documents, resources first
	 */
	public function buildDocuments(array $fiches, array $deletedKeys = array())
	{
		$jsonl = new EmbelcotaxJsonl(embelcotaxGetKeyPrefix(), $this->year, getDolGlobalString('EMBELCOTAX_FICHE_SCHEMA', EmbelcotaxJsonl::DEFAULT_FICHE_SCHEMA), getDolGlobalString('EMBELCOTAX_CONTACT_LANG', 'fr'), getDolGlobalString('EMBELCOTAX_COUNTRY_OVERRIDES'));
		$docs = array();
		if (!empty($fiches)) {
			$docs[] = $jsonl->contactDocument(embelcotaxGetContact());
			$docs[] = $jsonl->entityDocument($jsonl->debtorKey(), embelcotaxGetDebtor());
			foreach ($fiches as $f) {
				$docs[] = $jsonl->entityDocument($jsonl->beneficiaryKey((int) $f['fk_soc']), $this->beneficiaryData($f));
			}
			foreach ($fiches as $f) {
				$docs[] = $this->ficheDocument($jsonl, $f);
			}
		}
		foreach ($deletedKeys as $key) {
			$docs[] = EmbelcotaxJsonl::deleteFicheDocument($key);
		}
		return $docs;
	}

	/**
	 * Form document of one form row.
	 *
	 * @param EmbelcotaxJsonl     $jsonl Builder
	 * @param array<string,mixed> $f     Form row
	 * @return array<string,mixed>
	 */
	private function ficheDocument($jsonl, array $f)
	{
		$data = $this->beneficiaryData($f);
		$nature = trim((string) $f['nature_c']) !== '' ? (string) $f['nature_c'] : (string) ($data['nature_c'] ?? '');
		return $jsonl->ficheDocument(array(
			'socid' => (int) $f['fk_soc'],
			'key' => (string) $f['fiche_key'],
			'seq' => (string) $f['seq'],
			'amounts' => $f['amounts'],
			'paid' => (float) $f['amount_paid'],
			'nature_c' => $nature,
			'profession' => (string) ($data['profession'] ?? ''),
			'comment' => (string) $f['comment'],
			'replace' => !empty($f['sent_json']) && getDolGlobalInt('EMBELCOTAX_MARK_REPLACEMENT') > 0,
		));
	}

	/**
	 * Validate the declaration: checks, frozen snapshot, Belcotax file(s).
	 *
	 * @param User $user User
	 * @return int >0 OK, <0 KO ($this->errors holds the problems)
	 */
	public function validate($user)
	{
		$this->errors = array();
		if ($this->status !== self::STATUS_DRAFT) {
			$this->error = 'EBTErrorNotDraft';
			return -1;
		}
		$this->refreshAnomalies();
		$problems = $this->blockingProblems();
		if (!empty($problems)) {
			$this->error = 'EBTErrorBlockingAnomalies';
			foreach ($problems as $p) {
				$this->errors[] = (isset($p['name']) ? $p['name'] . ': ' : '') . $p['code'];
			}
			return -2;
		}
		$all = $this->getFiches();
		$included = array();
		$deleted = array();
		foreach ($all as $f) {
			if ((int) $f['included']) {
				$included[$f['rowid']] = $f;
			} elseif (!empty($f['sent_json'])) {
				$deleted[] = (string) $f['fiche_key'];
			}
		}
		if (empty($included) && empty($deleted)) {
			$this->error = 'EBTErrorNoFiche';
			return -3;
		}

		// Snapshot of the beneficiary data (live data, frozen from now on).
		$this->db->begin();
		foreach ($included as $id => $f) {
			$data = $this->beneficiaryData($f, true);
			$included[$id]['snapshot'] = json_encode($data);
			if (!$this->db->query("UPDATE " . MAIN_DB_PREFIX . "embelcotax_fiche SET snapshot = '" . $this->db->escape($included[$id]['snapshot']) . "' WHERE rowid = " . (int) $id)) {
				$this->db->rollback();
				$this->error = $this->db->lasterror();
				return -1;
			}
		}
		$this->status = self::STATUS_VALIDATED;

		// The full file describes the whole declaration: forms sent before and
		// excluded since are deleted in it too.
		$docs = $this->buildDocuments($included, $deleted);
		$content = EmbelcotaxJsonl::encode($docs);
		$validator = new EmbelcotaxSchemaValidator(dol_buildpath('/embelcotax/schemas/' . $this->year, 0));
		$schemaId = str_replace('{YEAR}', (string) $this->year, getDolGlobalString('EMBELCOTAX_FICHE_SCHEMA', EmbelcotaxJsonl::DEFAULT_FICHE_SCHEMA));
		$schemaProblems = $validator->hasSchema($schemaId)
			? $validator->validateFile($content)
			: array(array('line' => 0, 'key' => '', 'errors' => array('no official schema ' . $schemaId . ' shipped with the module')));
		if (!empty($schemaProblems)) {
			$this->db->rollback();
			$this->status = self::STATUS_DRAFT;
			$this->error = 'EBTErrorSchema';
			foreach ($schemaProblems as $p) {
				$this->errors[] = 'line ' . $p['line'] . ($p['key'] !== '' ? ' (' . $p['key'] . ')' : '') . ': ' . implode('; ', $p['errors']);
			}
			return -4;
		}

		// Corrective file: forms changed since the last sending + deletions.
		$corrective = null;
		if ($this->nb_sent > 0) {
			$jsonl = new EmbelcotaxJsonl(embelcotaxGetKeyPrefix(), $this->year, getDolGlobalString('EMBELCOTAX_FICHE_SCHEMA', EmbelcotaxJsonl::DEFAULT_FICHE_SCHEMA), getDolGlobalString('EMBELCOTAX_CONTACT_LANG', 'fr'), getDolGlobalString('EMBELCOTAX_COUNTRY_OVERRIDES'));
			$changed = array();
			foreach ($included as $id => $f) {
				$doc = $this->ficheDocument($jsonl, $f);
				$benef = $jsonl->entityDocument($jsonl->beneficiaryKey((int) $f['fk_soc']), $this->beneficiaryData($f));
				if ((string) $f['sent_json'] !== self::sentFingerprint($doc, $benef)) {
					$changed[$id] = $f;
				}
			}
			$corrective = (empty($changed) && empty($deleted)) ? '' : EmbelcotaxJsonl::encode($this->buildDocuments($changed, $deleted));
		}

		// Files are written under temporary names and only renamed once the
		// database is committed: a failure leaves neither orphan files nor a
		// declaration pointing to a missing file.
		$dir = embelcotaxOutputDir() . '/' . $this->year;
		$fail = function ($tmpFiles) {
			foreach ($tmpFiles as $t) {
				@unlink($t);
			}
			$this->db->rollback();
			$this->status = self::STATUS_DRAFT;
			$this->error = 'EBTErrorWriteFile';
			return -1;
		};
		if (dol_mkdir($dir) < 0 || !is_writable($dir)) {
			return $fail(array());
		}
		// One file name per sending round, so a file already sent is never overwritten.
		$stamp = dol_print_date(dol_now(), '%Y%m%d-%H%M%S') . '-r' . ($this->nb_sent + 1);
		$files = array('belcotax-28150-' . $this->year . '-' . $stamp . '.jsonl' => $content);
		if ($corrective !== null && $corrective !== '') {
			$files['belcotax-28150-' . $this->year . '-' . $stamp . '-correction.jsonl'] = $corrective;
		}
		$tmp = array();
		foreach ($files as $name => $data) {
			$t = $dir . '/.' . $name . '.tmp';
			if (file_put_contents($t, $data) !== strlen($data)) {
				return $fail(array_merge($tmp, array($t)));
			}
			$tmp[$name] = $t;
		}
		$names = array_keys($files);
		$this->file_name = $names[0];
		$this->file_hash = hash('sha256', $content);
		$this->file_corrective = $names[1] ?? '';
		$this->file_corrective_hash = $this->file_corrective !== '' ? hash('sha256', (string) $corrective) : '';
		$sql = "UPDATE " . MAIN_DB_PREFIX . "embelcotax_declaration SET status = 1, date_valid = '" . $this->db->idate(dol_now()) . "', fk_user_valid = " . (int) $user->id;
		$sql .= ", file_name = '" . $this->db->escape($this->file_name) . "', file_hash = '" . $this->db->escape($this->file_hash) . "'";
		$sql .= ", file_corrective = " . ($this->file_corrective !== '' ? "'" . $this->db->escape($this->file_corrective) . "'" : "NULL");
		$sql .= ", file_corrective_hash = " . ($this->file_corrective_hash !== '' ? "'" . $this->db->escape($this->file_corrective_hash) . "'" : "NULL");
		$sql .= " WHERE rowid = " . (int) $this->id;
		if (!$this->db->query($sql) || !$this->updateTotals()) {
			return $fail($tmp);
		}
		$this->db->commit();
		foreach ($tmp as $name => $t) {
			if (!@rename($t, $dir . '/' . $name)) {
				// Database already committed: report it, the file can be produced again by reopening and validating.
				$this->error = 'EBTErrorWriteFile';
				dol_syslog('embelcotax: cannot rename ' . $t, LOG_ERR);
				return -1;
			}
		}
		$this->date_valid = dol_now();
		$this->log($user, 'validate', $this->file_name . ' sha256=' . $this->file_hash . ($this->file_corrective !== '' ? ' + ' . $this->file_corrective : ''));
		return 1;
	}

	/**
	 * Fingerprint of what was sent for a form (form + beneficiary resource),
	 * used to detect the forms to resend in a corrective file.
	 *
	 * @param array<string,mixed> $ficheDoc Form document
	 * @param array<string,mixed> $benefDoc Beneficiary resource
	 * @return string
	 */
	public static function sentFingerprint(array $ficheDoc, array $benefDoc)
	{
		unset($ficheDoc['2205']);
		return json_encode(array('f' => $ficheDoc, 'b' => $benefDoc));
	}

	/**
	 * Record that the file was sent to Belcotax-on-web.
	 *
	 * @param User   $user User
	 * @param string $ref  Reference of the sending in Belcotax-on-web
	 * @param int    $date Sending date
	 * @return int
	 */
	public function markSent($user, $ref, $date)
	{
		if ($this->status !== self::STATUS_VALIDATED) {
			$this->error = 'EBTErrorNotValidated';
			return -1;
		}
		$jsonl = new EmbelcotaxJsonl(embelcotaxGetKeyPrefix(), $this->year, getDolGlobalString('EMBELCOTAX_FICHE_SCHEMA', EmbelcotaxJsonl::DEFAULT_FICHE_SCHEMA), getDolGlobalString('EMBELCOTAX_CONTACT_LANG', 'fr'), getDolGlobalString('EMBELCOTAX_COUNTRY_OVERRIDES'));
		$this->db->begin();
		foreach ($this->getFiches() as $f) {
			if ((int) $f['included']) {
				$fp = self::sentFingerprint($this->ficheDocument($jsonl, $f), $jsonl->entityDocument($jsonl->beneficiaryKey((int) $f['fk_soc']), $this->beneficiaryData($f)));
				$sql = "UPDATE " . MAIN_DB_PREFIX . "embelcotax_fiche SET sent_json = '" . $this->db->escape($fp) . "' WHERE rowid = " . (int) $f['rowid'];
			} else {
				$sql = "UPDATE " . MAIN_DB_PREFIX . "embelcotax_fiche SET sent_json = NULL WHERE rowid = " . (int) $f['rowid'];
			}
			if (!$this->db->query($sql)) {
				$this->db->rollback();
				return -1;
			}
		}
		$sql = "UPDATE " . MAIN_DB_PREFIX . "embelcotax_declaration SET status = 2, nb_sent = nb_sent + 1, sent_ref = '" . $this->db->escape(trim((string) $ref)) . "'";
		$sql .= ", date_sent = '" . $this->db->idate($date ?: dol_now()) . "', fk_user_sent = " . (int) $user->id . " WHERE rowid = " . (int) $this->id;
		if (!$this->db->query($sql)) {
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		$this->status = self::STATUS_SENT;
		$this->nb_sent++;
		$this->sent_ref = trim((string) $ref);
		$this->log($user, 'sent', $this->sent_ref);
		return 1;
	}

	/**
	 * Reopen a validated or sent declaration to correct it.
	 *
	 * @param User $user User
	 * @return int
	 */
	public function reopen($user)
	{
		if ($this->status === self::STATUS_DRAFT) {
			return 0;
		}
		if (!$this->db->query("UPDATE " . MAIN_DB_PREFIX . "embelcotax_declaration SET status = 0 WHERE rowid = " . (int) $this->id)) {
			return -1;
		}
		$this->status = self::STATUS_DRAFT;
		$this->log($user, 'reopen', '');
		return 1;
	}

	/**
	 * Delete a draft declaration that was never sent.
	 *
	 * @param User $user User
	 * @return int
	 */
	public function delete($user)
	{
		if ($this->status !== self::STATUS_DRAFT || $this->nb_sent > 0) {
			$this->error = 'EBTErrorCannotDelete';
			return -1;
		}
		$this->db->begin();
		$ok = $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "embelcotax_fiche WHERE fk_declaration = " . (int) $this->id)
			&& $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "embelcotax_log WHERE fk_declaration = " . (int) $this->id)
			&& $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "embelcotax_declaration WHERE rowid = " . (int) $this->id);
		if (!$ok) {
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		// Files of every validation round of this never-sent declaration.
		foreach ((array) glob(embelcotaxOutputDir() . '/' . (int) $this->year . '/belcotax-28150-' . (int) $this->year . '-*.jsonl') as $file) {
			@unlink($file);
		}
		return 1;
	}

	/**
	 * List of the declarations of the entity.
	 *
	 * @param DoliDB $db Database handler
	 * @return array<int,object>
	 */
	public static function listAll($db)
	{
		global $conf;
		$out = array();
		$resql = $db->query("SELECT rowid, year, status, nb_fiches, total, date_valid, date_sent, sent_ref FROM " . MAIN_DB_PREFIX . "embelcotax_declaration WHERE entity = " . (int) $conf->entity . " ORDER BY year DESC");
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				$obj->date_valid = $db->jdate($obj->date_valid);
				$obj->date_sent = $db->jdate($obj->date_sent);
				$out[] = $obj;
			}
		}
		return $out;
	}
}
