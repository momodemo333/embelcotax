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
 * \file    class/embelcotaxaggregator.class.php
 * \ingroup embelcotax
 * \brief   Amounts of the 281.50 forms, computed from supplier invoice lines
 *          and payments. Pure logic: the database access is in
 *          EmbelcotaxRepository.
 *
 * Rules (notice to debtors, form 281.50):
 *  - rubric a) commissions, b) fees, c) benefits in kind, d) expenses
 *    incurred on behalf of the beneficiary;
 *  - amounts excluding VAT, except benefits in kind (VAT included, cost
 *    actually borne);
 *  - credit notes are deducted; an amount is never negative;
 *  - total (e) = amounts relating to the year (invoice date in the year);
 *  - amount actually paid in the year (g) = payments of the year, whatever
 *    the year of the invoice, brought back to the declared basis of the
 *    invoice (pro rata of the retained lines in the invoice total incl. VAT);
 *  - no form when the total per beneficiary does not exceed the threshold
 *    (250 EUR since 2022).
 */

class EmbelcotaxAggregator
{
	const RUBRICS = array('a', 'b', 'c', 'd');

	/** Default threshold per beneficiary and per year (art. 57, al. 4, CIR 92). */
	const DEFAULT_THRESHOLD = 250.0;

	/** @var array<string,string> accounting account prefix => rubric */
	private $accountRules = array();

	/** @var array<int,string> product/service category id => rubric */
	private $categoryRules = array();

	/** @var bool Ignore lines that match no rule (instead of using the default rubric of the beneficiary) */
	private $onlyMapped = false;

	/** @var float */
	private $threshold = self::DEFAULT_THRESHOLD;

	/**
	 * @param array<string,string> $accountRules  Account prefix => rubric
	 * @param array<int,string>    $categoryRules Category id => rubric
	 * @param bool                 $onlyMapped    Only lines matching a rule are retained
	 * @param float                $threshold     Threshold per beneficiary
	 */
	public function __construct(array $accountRules = array(), array $categoryRules = array(), $onlyMapped = false, $threshold = self::DEFAULT_THRESHOLD)
	{
		foreach ($accountRules as $prefix => $rubric) {
			$prefix = trim((string) $prefix);
			if ($prefix !== '' && in_array($rubric, self::RUBRICS, true)) {
				$this->accountRules[$prefix] = $rubric;
			}
		}
		// Longest prefix first.
		uksort($this->accountRules, function ($x, $y) {
			return strlen((string) $y) - strlen((string) $x) ?: strcmp((string) $x, (string) $y);
		});
		foreach ($categoryRules as $catId => $rubric) {
			if ((int) $catId > 0 && in_array($rubric, self::RUBRICS, true)) {
				$this->categoryRules[(int) $catId] = $rubric;
			}
		}
		$this->onlyMapped = (bool) $onlyMapped;
		$this->threshold = (float) $threshold;
	}

	/**
	 * Rubric of an invoice line, or null when the line is not retained.
	 *
	 * @param array<string,mixed> $line          Line (account, categories)
	 * @param string              $defaultRubric Default rubric of the beneficiary ('' = none)
	 * @param bool                $onlyMapped    Beneficiary setting: only lines matching a rule
	 * @return string|null
	 */
	public function rubricOfLine(array $line, $defaultRubric, $onlyMapped = false)
	{
		$account = trim((string) ($line['account'] ?? ''));
		if ($account !== '') {
			foreach ($this->accountRules as $prefix => $rubric) {
				if (strpos($account, (string) $prefix) === 0) {
					return $rubric;
				}
			}
		}
		foreach ((array) ($line['categories'] ?? array()) as $catId) {
			if (isset($this->categoryRules[(int) $catId])) {
				return $this->categoryRules[(int) $catId];
			}
		}
		if ($this->onlyMapped || $onlyMapped) {
			return null;
		}
		return in_array($defaultRubric, self::RUBRICS, true) ? $defaultRubric : null;
	}

	/**
	 * Compute the amounts of every beneficiary.
	 *
	 * @param array<int,array<string,mixed>> $beneficiaries socid => [rubric, only_mapped]
	 * @param array<int,array<string,mixed>> $lines         Lines of supplier invoices of these third parties:
	 *                                                      socid, invoice_id, invoice_ref, invoice_type, datef, in_year (bool),
	 *                                                      line_id, total_ht, total_ttc, account, categories[], label,
	 *                                                      basis_only (bool), credits_previous_year (bool)
	 * @param array<int,array<string,mixed>> $invoices      invoice_id => [total_ttc]
	 * @param array<int,array<string,mixed>> $payments      Payments of the year: socid, invoice_id, amount (incl. VAT; negative for refunds)
	 * @return array<int,array<string,mixed>> socid => result (see emptyResult())
	 */
	public function compute(array $beneficiaries, array $lines, array $invoices, array $payments)
	{
		$results = array();
		$basisByInvoice = array();
		$settledByDiscount = array();

		foreach ($lines as $line) {
			$socid = (int) $line['socid'];
			if (!isset($beneficiaries[$socid])) {
				continue;
			}
			// Discount from a credit note or an excess payment: not an amount of
			// the form (the credit note is deducted on its own), and the part of
			// the invoice it settles was not paid in money in the year.
			if (!empty($line['basis_only'])) {
				$settledByDiscount[(int) $line['invoice_id']] = ($settledByDiscount[(int) $line['invoice_id']] ?? 0) + (float) $line['total_ttc'];
				continue;
			}
			$b = $beneficiaries[$socid];
			$rubric = $this->rubricOfLine($line, (string) ($b['rubric'] ?? ''), !empty($b['only_mapped']));
			if ($rubric === null) {
				// Subject supplier whose lines match no rule and who has no default
				// rubric (and is not limited to mapped lines on purpose): never drop
				// it silently, the form would be missing from the declaration.
				if (!empty($line['in_year']) && !$this->onlyMapped && empty($b['only_mapped'])) {
					if (!isset($results[$socid])) {
						$results[$socid] = self::emptyResult();
					}
					if (!in_array('LinesWithoutRubric', $results[$socid]['alerts'], true)) {
						$results[$socid]['alerts'][] = 'LinesWithoutRubric';
					}
					$results[$socid]['unassigned'] += (float) $line['total_ht'];
				}
				continue;
			}
			$amount = ($rubric === 'c') ? (float) $line['total_ttc'] : (float) $line['total_ht'];
			$invoiceId = (int) $line['invoice_id'];
			$basisByInvoice[$invoiceId] = ($basisByInvoice[$invoiceId] ?? 0) + $amount;

			if (empty($line['in_year'])) {
				continue;
			}
			if (!isset($results[$socid])) {
				$results[$socid] = self::emptyResult();
			}
			if (!empty($line['credits_previous_year']) && !in_array('CreditNoteOnPreviousYear', $results[$socid]['alerts'], true)) {
				// A credit note of the year on an invoice of a previous year lowers
				// this year's total: the accountant may prefer a correction of the
				// form of the year of the invoice.
				$results[$socid]['alerts'][] = 'CreditNoteOnPreviousYear';
			}
			$results[$socid]['raw'][$rubric] += $amount;
			$results[$socid]['lines'][] = array(
				'invoice_id' => $invoiceId,
				'invoice_ref' => (string) ($line['invoice_ref'] ?? ''),
				'invoice_type' => (int) ($line['invoice_type'] ?? 0),
				'datef' => $line['datef'] ?? null,
				'line_id' => (int) ($line['line_id'] ?? 0),
				'label' => (string) ($line['label'] ?? ''),
				'rubric' => $rubric,
				'amount' => $amount,
			);
			$results[$socid]['invoices'][$invoiceId] = true;
		}

		foreach ($payments as $p) {
			$socid = (int) $p['socid'];
			$invoiceId = (int) $p['invoice_id'];
			if (!isset($beneficiaries[$socid]) || empty($basisByInvoice[$invoiceId])) {
				continue;
			}
			// Total before the discounts settled by credit: the payment of the
			// year is spread over every line of the invoice, discount excluded.
			$ttc = (float) ($invoices[$invoiceId]['total_ttc'] ?? 0) - (float) ($settledByDiscount[$invoiceId] ?? 0);
			if (abs($ttc) < 0.005) {
				continue;
			}
			if (!isset($results[$socid])) {
				$results[$socid] = self::emptyResult();
			}
			$results[$socid]['raw_paid'] += (float) $p['amount'] * $basisByInvoice[$invoiceId] / $ttc;
		}

		foreach ($results as $socid => &$r) {
			$total = 0.0;
			foreach (self::RUBRICS as $rub) {
				$v = round($r['raw'][$rub], 2);
				if ($v < 0) {
					$r['alerts'][] = 'NegativeRubric_' . $rub;
					$v = 0.0;
				}
				$r['amounts'][$rub] = $v;
				$total += $v;
			}
			$r['total'] = round($total, 2);
			$paid = round($r['raw_paid'], 2);
			if ($paid < 0) {
				$r['alerts'][] = 'NegativePaid';
				$paid = 0.0;
			}
			$r['paid'] = $paid;
			$r['above_threshold'] = $r['total'] > $this->threshold;
			if (!$r['above_threshold'] && $r['paid'] > $this->threshold) {
				$r['alerts'][] = 'PaidAboveThresholdTotalBelow';
			}
			$r['invoices'] = array_keys($r['invoices']);
		}
		unset($r);

		return $results;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function emptyResult()
	{
		return array(
			'raw' => array('a' => 0.0, 'b' => 0.0, 'c' => 0.0, 'd' => 0.0),
			'raw_paid' => 0.0,
			'unassigned' => 0.0,
			'amounts' => array('a' => 0.0, 'b' => 0.0, 'c' => 0.0, 'd' => 0.0),
			'total' => 0.0,
			'paid' => 0.0,
			'above_threshold' => false,
			'lines' => array(),
			'invoices' => array(),
			'alerts' => array(),
		);
	}

	/**
	 * Total of the four rubrics, rounded.
	 *
	 * @param array<string,float> $amounts a, b, c, d
	 * @return float
	 */
	public static function total(array $amounts)
	{
		$t = 0.0;
		foreach (self::RUBRICS as $rub) {
			$t += round((float) ($amounts[$rub] ?? 0), 2);
		}
		return round($t, 2);
	}
}
