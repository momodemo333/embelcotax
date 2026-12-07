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
 * \file    class/embelcotaxrepository.class.php
 * \ingroup embelcotax
 * \brief   Database reads of emBelcotax: supplier invoice lines, payments,
 *          candidate beneficiaries, rubric rules.
 *
 * Supplier invoices retained: validated or paid (fk_statut 1 or 2), of the
 * current entity, all types (standard, replacement, credit note, deposit).
 * Abandoned invoices (fk_statut 3) are left out. A line that consumes a
 * discount coming from a credit note or an excess payment only counts in the
 * basis of the payments (see loadYearData); a line that consumes a deposit
 * is kept (the deposit invoice is counted too).
 * Accounting account of a line: the account of the bookkeeping ventilation,
 * otherwise the purchase account of the product.
 */

dol_include_once('/embelcotax/class/embelcotaxidentifiers.class.php');

class EmbelcotaxRepository
{
	/** @var DoliDB */
	private $db;

	/** @var int */
	private $entity;

	/**
	 * @param DoliDB $db     Database handler
	 * @param int    $entity Entity
	 */
	public function __construct($db, $entity)
	{
		$this->db = $db;
		$this->entity = (int) $entity;
	}

	/**
	 * @param int $year Year
	 * @return array{0:string,1:string} SQL bounds (first and last second of the year)
	 */
	private function bounds($year)
	{
		return array(
			$this->db->idate(dol_mktime(0, 0, 0, 1, 1, (int) $year)),
			$this->db->idate(dol_mktime(23, 59, 59, 12, 31, (int) $year)),
		);
	}

	/**
	 * Rubric rules of the entity.
	 *
	 * @return array{account:array<string,string>,category:array<int,string>,rows:array<int,object>}|null Null on SQL error ($this->error)
	 */
	public function getRules()
	{
		$out = array('account' => array(), 'category' => array(), 'rows' => array());
		$resql = $this->db->query("SELECT rowid, rule_type, rule_value, rubric FROM " . MAIN_DB_PREFIX . "embelcotax_rule WHERE entity = " . $this->entity . " ORDER BY rule_type, rule_value");
		if (!$resql) {
			return $this->fail('getRules');
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$out['rows'][] = $obj;
			if ($obj->rule_type === 'account') {
				$out['account'][(string) $obj->rule_value] = (string) $obj->rubric;
			} elseif ($obj->rule_type === 'category') {
				$out['category'][(int) $obj->rule_value] = (string) $obj->rubric;
			}
		}
		return $out;
	}

	/** @var string Last SQL error */
	public $error = '';

	/**
	 * Record an SQL error.
	 *
	 * @param string $where Method
	 * @return null
	 */
	private function fail($where)
	{
		$this->error = $where . ': ' . $this->db->lasterror();
		dol_syslog('embelcotax: ' . $this->error, LOG_ERR);
		return null;
	}

	/**
	 * Third parties marked as subject to 281.50, with their settings.
	 *
	 * @return array<int,array<string,mixed>>|null socid => [rubric, only_mapped]; null on SQL error
	 */
	public function getSubjectBeneficiaries()
	{
		$out = array();
		$sql = "SELECT b.fk_soc, b.rubric, b.only_mapped FROM " . MAIN_DB_PREFIX . "embelcotax_beneficiary as b";
		$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "societe as s ON s.rowid = b.fk_soc";
		$sql .= " WHERE b.entity = " . $this->entity . " AND b.subject = 'yes'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			return $this->fail('getSubjectBeneficiaries');
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$out[(int) $obj->fk_soc] = array('rubric' => (string) $obj->rubric, 'only_mapped' => (int) $obj->only_mapped);
		}
		return $out;
	}

	/**
	 * Ids of the invoices of these third parties that have a payment in the year.
	 *
	 * @param int   $year   Year
	 * @param int[] $socids Third parties
	 * @return int[]|null Null on SQL error
	 */
	private function invoicesPaidInYear($year, array $socids)
	{
		if (empty($socids)) {
			return array();
		}
		list($start, $end) = $this->bounds($year);
		$sql = "SELECT DISTINCT pf.fk_facturefourn FROM " . MAIN_DB_PREFIX . "paiementfourn_facturefourn as pf";
		$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "paiementfourn as p ON p.rowid = pf.fk_paiementfourn";
		$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "facture_fourn as f ON f.rowid = pf.fk_facturefourn";
		$sql .= " WHERE f.entity = " . $this->entity . " AND f.fk_soc IN (" . implode(',', array_map('intval', $socids)) . ")";
		$sql .= " AND p.datep BETWEEN '" . $start . "' AND '" . $end . "'";
		$out = array();
		$resql = $this->db->query($sql);
		if (!$resql) {
			return $this->fail('invoicesPaidInYear');
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$out[] = (int) $obj->fk_facturefourn;
		}
		return $out;
	}

	/**
	 * Lines, invoices and payments needed to compute the forms of a year.
	 *
	 * A line that consumes a discount coming from a credit note or from an
	 * excess payment (source invoice of any type but a deposit) is marked
	 * "basis_only": it is left out of the amounts (the credit note is already
	 * deducted, an excess payment is not a reduction of the expense), and the
	 * part of the invoice it settles is left out of the payment pro rata.
	 *
	 * @param int   $year   Year
	 * @param int[] $socids Third parties
	 * @return array{lines:array<int,array<string,mixed>>,invoices:array<int,array<string,mixed>>,payments:array<int,array<string,mixed>>}|null Null on SQL error
	 */
	public function loadYearData($year, array $socids)
	{
		$data = array('lines' => array(), 'invoices' => array(), 'payments' => array());
		$socids = array_values(array_filter(array_map('intval', $socids)));
		if (empty($socids)) {
			return $data;
		}
		list($start, $end) = $this->bounds($year);
		$paidIds = $this->invoicesPaidInYear($year, $socids);
		if ($paidIds === null) {
			return null;
		}

		$sql = "SELECT f.rowid as invoice_id, f.ref, f.ref_supplier, f.type, f.datef, f.fk_soc, f.total_ttc as invoice_ttc,";
		$sql .= " d.rowid as line_id, d.total_ht, d.total_ttc, d.fk_product, d.label, d.description, d.fk_remise_except,";
		$sql .= " aa.account_number, p.accountancy_code_buy, src.type as discount_source_type, orig.datef as credited_datef";
		$sql .= " FROM " . MAIN_DB_PREFIX . "facture_fourn as f";
		$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "facture_fourn_det as d ON d.fk_facture_fourn = f.rowid";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "accounting_account as aa ON aa.rowid = d.fk_code_ventilation AND d.fk_code_ventilation > 0";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON p.rowid = d.fk_product";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "societe_remise_except as re ON re.rowid = d.fk_remise_except";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "facture_fourn as src ON src.rowid = re.fk_invoice_supplier_source";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "facture_fourn as orig ON orig.rowid = f.fk_facture_source AND f.type = 2";
		$sql .= " WHERE f.entity = " . $this->entity . " AND f.fk_statut IN (1, 2)";
		$sql .= " AND f.fk_soc IN (" . implode(',', $socids) . ")";
		$sql .= " AND ((f.datef BETWEEN '" . $start . "' AND '" . $end . "')";
		if (!empty($paidIds)) {
			$sql .= " OR f.rowid IN (" . implode(',', $paidIds) . ")";
		}
		$sql .= ")";
		$sql .= " ORDER BY f.datef, f.rowid, d.rang, d.rowid";
		$resql = $this->db->query($sql);
		if (!$resql) {
			return $this->fail('loadYearData');
		}
		$products = array();
		$yStart = dol_mktime(0, 0, 0, 1, 1, (int) $year);
		$yEnd = dol_mktime(23, 59, 59, 12, 31, (int) $year);
		while ($obj = $this->db->fetch_object($resql)) {
			$datef = $this->db->jdate($obj->datef);
			$account = (string) ($obj->account_number ?: $obj->accountancy_code_buy);
			$label = (string) ($obj->label ?: dol_trunc(dol_string_nohtmltag((string) $obj->description), 80));
			$credited = $obj->credited_datef ? $this->db->jdate($obj->credited_datef) : null;
			$data['lines'][] = array(
				'socid' => (int) $obj->fk_soc,
				'invoice_id' => (int) $obj->invoice_id,
				'invoice_ref' => (string) $obj->ref,
				'invoice_type' => (int) $obj->type,
				'datef' => $datef,
				'in_year' => ($datef >= $yStart && $datef <= $yEnd),
				'line_id' => (int) $obj->line_id,
				'total_ht' => (float) $obj->total_ht,
				'total_ttc' => (float) $obj->total_ttc,
				'account' => $account,
				'categories' => array(),
				'fk_product' => (int) $obj->fk_product,
				'label' => $label,
				'basis_only' => ((int) $obj->fk_remise_except > 0 && $obj->discount_source_type !== null && (int) $obj->discount_source_type !== 3),
				'credits_previous_year' => ($credited !== null && $credited < $yStart),
			);
			$data['invoices'][(int) $obj->invoice_id] = array('total_ttc' => (float) $obj->invoice_ttc);
			if ((int) $obj->fk_product > 0) {
				$products[(int) $obj->fk_product] = array();
			}
		}
		// Categories of the products and services of the lines.
		if (!empty($products)) {
			$resql = $this->db->query("SELECT fk_product, fk_categorie FROM " . MAIN_DB_PREFIX . "categorie_product WHERE fk_product IN (" . implode(',', array_keys($products)) . ")");
			if (!$resql) {
				return $this->fail('loadYearData categories');
			}
			while ($obj = $this->db->fetch_object($resql)) {
				$products[(int) $obj->fk_product][] = (int) $obj->fk_categorie;
			}
			foreach ($data['lines'] as &$l) {
				if ($l['fk_product'] > 0) {
					$l['categories'] = $products[$l['fk_product']];
				}
			}
			unset($l);
		}

		// Payments of the year (amounts incl. VAT, negative for refunds of credit notes).
		$sql = "SELECT pf.fk_facturefourn, pf.amount, f.fk_soc FROM " . MAIN_DB_PREFIX . "paiementfourn_facturefourn as pf";
		$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "paiementfourn as p ON p.rowid = pf.fk_paiementfourn";
		$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "facture_fourn as f ON f.rowid = pf.fk_facturefourn";
		$sql .= " WHERE f.entity = " . $this->entity . " AND f.fk_statut IN (1, 2) AND f.fk_soc IN (" . implode(',', $socids) . ")";
		$sql .= " AND p.datep BETWEEN '" . $start . "' AND '" . $end . "'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			return $this->fail('loadYearData payments');
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$data['payments'][] = array('socid' => (int) $obj->fk_soc, 'invoice_id' => (int) $obj->fk_facturefourn, 'amount' => (float) $obj->amount);
		}
		return $data;
	}

	/**
	 * Suppliers with validated invoices in the year, with the signals that
	 * help deciding whether they need a 281.50 form.
	 *
	 * @param int $year Year
	 * @return array<int,array<string,mixed>> socid => candidate
	 */
	public function getCandidates($year)
	{
		list($start, $end) = $this->bounds($year);
		$rules = $this->getRules() ?: array('account' => array(), 'category' => array(), 'rows' => array());
		$sql = "SELECT s.rowid as socid, s.nom as name, s.tva_intra, s.siren, s.fk_typent, s.status as soc_status, c.code as country_code, t.code as typent_code,";
		$sql .= " b.subject, f.rowid as invoice_id, f.type,";
		$sql .= " d.total_ht, d.tva_tx, aa.account_number, p.accountancy_code_buy, d.fk_product";
		$sql .= " FROM " . MAIN_DB_PREFIX . "facture_fourn as f";
		$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "societe as s ON s.rowid = f.fk_soc";
		$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "facture_fourn_det as d ON d.fk_facture_fourn = f.rowid";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "c_country as c ON c.rowid = s.fk_pays";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "c_typent as t ON t.id = s.fk_typent";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "embelcotax_beneficiary as b ON b.fk_soc = s.rowid AND b.entity = " . $this->entity;
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "accounting_account as aa ON aa.rowid = d.fk_code_ventilation AND d.fk_code_ventilation > 0";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON p.rowid = d.fk_product";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "societe_remise_except as re ON re.rowid = d.fk_remise_except";
		$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "facture_fourn as src ON src.rowid = re.fk_invoice_supplier_source";
		$sql .= " WHERE f.entity = " . $this->entity . " AND f.fk_statut IN (1, 2)";
		$sql .= " AND f.datef BETWEEN '" . $start . "' AND '" . $end . "'";
		// Discounts from credit notes / excess payments: the credit note is already counted.
		$sql .= " AND (d.fk_remise_except IS NULL OR d.fk_remise_except = 0 OR src.type IS NULL OR src.type = 3)";
		$resql = $this->db->query($sql);
		$out = array();
		if (!$resql) {
			dol_syslog('embelcotax: getCandidates ' . $this->db->lasterror(), LOG_ERR);
			return $out;
		}
		$productCats = array();
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = $obj;
			if ((int) $obj->fk_product > 0) {
				$productCats[(int) $obj->fk_product] = array();
			}
		}
		if (!empty($productCats) && !empty($rules['category'])) {
			$r2 = $this->db->query("SELECT fk_product, fk_categorie FROM " . MAIN_DB_PREFIX . "categorie_product WHERE fk_product IN (" . implode(',', array_keys($productCats)) . ")");
			if ($r2) {
				while ($o = $this->db->fetch_object($r2)) {
					$productCats[(int) $o->fk_product][] = (int) $o->fk_categorie;
				}
			}
		}
		foreach ($rows as $obj) {
			$socid = (int) $obj->socid;
			if (!isset($out[$socid])) {
				$country = (string) $obj->country_code;
				$out[$socid] = array(
					'socid' => $socid,
					'name' => (string) $obj->name,
					'country_code' => $country,
					'tva_intra' => (string) $obj->tva_intra,
					'typent_code' => (string) $obj->typent_code,
					'subject' => $obj->subject === null ? null : (string) $obj->subject,
					'total_ht' => 0.0,
					'mapped_ht' => 0.0,
					'vat_ht' => 0.0,
					'invoices' => array(),
					'signals' => array(),
				);
			}
			$o = &$out[$socid];
			$o['total_ht'] += (float) $obj->total_ht;
			$o['invoices'][(int) $obj->invoice_id] = true;
			if ((float) $obj->tva_tx > 0) {
				$o['vat_ht'] += (float) $obj->total_ht;
			}
			$account = (string) ($obj->account_number ?: $obj->accountancy_code_buy);
			$mapped = false;
			foreach ($rules['account'] as $prefix => $rub) {
				if ($account !== '' && strpos($account, (string) $prefix) === 0) {
					$mapped = true;
					break;
				}
			}
			if (!$mapped && (int) $obj->fk_product > 0) {
				foreach ($productCats[(int) $obj->fk_product] ?? array() as $cat) {
					if (isset($rules['category'][$cat])) {
						$mapped = true;
						break;
					}
				}
			}
			if ($mapped) {
				$o['mapped_ht'] += (float) $obj->total_ht;
			}
			unset($o);
		}
		$threshold = (float) getDolGlobalString('EMBELCOTAX_THRESHOLD', '250');
		foreach ($out as &$o) {
			$o['nb_invoices'] = count($o['invoices']);
			$o['total_ht'] = round($o['total_ht'], 2);
			$o['mapped_ht'] = round($o['mapped_ht'], 2);
			if (trim($o['tva_intra']) === '') {
				$o['signals'][] = 'NoVatNumber';
			}
			if (round($o['vat_ht'], 2) == 0.0 && $o['total_ht'] > 0) {
				$o['signals'][] = 'NoVatCharged';
			}
			if ($o['country_code'] !== '' && !EmbelcotaxIdentifiers::isEeaCountry($o['country_code'])) {
				$o['signals'][] = 'OutsideEea';
			}
			if ($o['mapped_ht'] > 0) {
				$o['signals'][] = 'MappedAccount';
			}
			if ($o['typent_code'] === 'TE_PRIVATE') {
				$o['signals'][] = 'PrivateIndividual';
			}
			$o['above_threshold'] = $o['total_ht'] > $threshold;
			unset($o['invoices']);
		}
		unset($o);
		return $out;
	}
}
