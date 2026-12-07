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
 * \file    class/embelcotaxexport.class.php
 * \ingroup embelcotax
 * \brief   Control exports of a declaration: CSV, PDF summary (takes the
 *          place of the 325.50 summary, which no longer exists in
 *          Belcotax-on-web 2.0) and PDF copy of each form for the beneficiary.
 */

dol_include_once('/embelcotax/class/embelcotaxdeclaration.class.php');
dol_include_once('/embelcotax/class/embelcotaxidentifiers.class.php');

class EmbelcotaxExport
{
	/** @var EmbelcotaxDeclaration */
	private $decl;

	/** @var bool Show national numbers in clear */
	private $sensitive;

	/**
	 * Value of a CSV cell: a text a spreadsheet would read as a formula (first
	 * character = + - @, tab, carriage return or line feed) is prefixed with a
	 * quote.
	 *
	 * @param mixed $c Value
	 * @return string
	 */
	public static function csvCell($c)
	{
		$c = (string) $c;
		if ($c === '') {
			return $c;
		}
		if ($c[0] === "\t" || $c[0] === "\r" || $c[0] === "\n") {
			return "'" . $c;
		}
		return (strpos('=+-@', $c[0]) !== false && !is_numeric($c)) ? "'" . $c : $c;
	}

	/**
	 * @param EmbelcotaxDeclaration $decl      Declaration
	 * @param bool                  $sensitive National numbers in clear
	 */
	public function __construct($decl, $sensitive)
	{
		$this->decl = $decl;
		$this->sensitive = (bool) $sensitive;
	}

	/**
	 * Identifier shown for a beneficiary.
	 *
	 * @param array<string,string> $d Entity data
	 * @return string
	 */
	private function identifier(array $d)
	{
		$parts = array();
		if (!empty($d['ssin'])) {
			$parts[] = 'NN ' . EmbelcotaxIdentifiers::formatSsin($d['ssin'], !$this->sensitive);
		}
		if (!empty($d['cbe'])) {
			$parts[] = 'BCE ' . EmbelcotaxIdentifiers::formatCbe($d['cbe']);
		}
		if (empty($parts) && !empty($d['vat'])) {
			$parts[] = (string) $d['vat'];
		}
		return implode(' / ', $parts);
	}

	/**
	 * CSV content (separator ;, UTF-8 with BOM for spreadsheets).
	 *
	 * @return string
	 */
	public function csv()
	{
		global $langs;
		$rows = array();
		$rows[] = array('seq', 'key', 'third_party_id', 'beneficiary', 'kind', 'identifier', 'country', 'a_commissions', 'b_fees', 'c_benefits', 'c_nature', 'd_expenses', 'e_total', 'g_paid', 'included', 'manual', 'anomalies');
		foreach ($this->decl->getFiches() as $f) {
			$d = $this->decl->beneficiaryData($f);
			$name = $d['kind'] === 'person' && trim($d['lastname'] . $d['firstname']) !== '' ? trim($d['lastname'] . ' ' . $d['firstname']) : $d['name'];
			$an = array();
			foreach ($f['anomalies'] as $a) {
				$an[] = $langs->transnoentitiesnoconv('EBTAnomaly_' . $a['code']);
			}
			$rows[] = array(
				$f['seq'], $f['fiche_key'], $f['fk_soc'], $name, $d['kind'], $this->identifier($d), $d['country_iso'],
				self::num($f['amounts']['a']), self::num($f['amounts']['b']), self::num($f['amounts']['c']), trim((string) $f['nature_c']) !== '' ? $f['nature_c'] : $d['nature_c'], self::num($f['amounts']['d']),
				self::num($f['total']), self::num($f['amount_paid']), (int) $f['included'], (int) $f['manual'], implode(', ', $an),
			);
		}
		$out = "\xEF\xBB\xBF";
		foreach ($rows as $r) {
			$cells = array();
			foreach ($r as $c) {
				$cells[] = '"' . str_replace('"', '""', self::csvCell($c)) . '"';
			}
			$out .= implode(';', $cells) . "\r\n";
		}
		return $out;
	}

	/**
	 * Amount with a decimal comma (Belgian spreadsheets).
	 *
	 * @param float $v Amount
	 * @return string
	 */
	private static function num($v)
	{
		return number_format((float) $v, 2, ',', '');
	}

	/**
	 * Amount for the PDF.
	 *
	 * @param float $v Amount
	 * @return string
	 */
	private static function eur($v)
	{
		return number_format((float) $v, 2, ',', '.');
	}

	/**
	 * Build a PDF and return its content.
	 *
	 * @param string   $mode     'summary' or 'forms'
	 * @param int|null $ficheId  Only this form (mode 'forms')
	 * @return string PDF bytes
	 */
	public function pdf($mode, $ficheId = null)
	{
		global $langs, $mysoc;
		require_once DOL_DOCUMENT_ROOT . '/core/lib/pdf.lib.php';
		$langs->loadLangs(array('main', 'companies', 'embelcotax@embelcotax'));
		$format = pdf_getFormat();
		$pdf = pdf_getInstance(array($format['width'], $format['height']));
		$pdf->SetAutoPageBreak(true, 15);
		$pdf->setPrintHeader(false);
		$pdf->setPrintFooter(false);
		$pdf->SetMargins(12, 12, 12);
		$pdf->SetFont(pdf_getPDFFont($langs), '', 9);
		$pdf->SetCreator('Dolibarr emBelcotax');
		$pdf->SetTitle('281.50 ' . $this->decl->year);

		$debtor = embelcotaxGetDebtor();
		$debtorHtml = '<b>' . dol_escape_htmltag($debtor['name']) . '</b><br>' . dol_escape_htmltag(trim($debtor['street'] . ' ' . $debtor['number'] . ($debtor['box'] !== '' ? ' bte ' . $debtor['box'] : ''))) . '<br>'
			. dol_escape_htmltag($debtor['zip'] . ' ' . $debtor['town']) . '<br>' . ($debtor['cbe'] !== '' ? 'BCE/KBO ' . EmbelcotaxIdentifiers::formatCbe($debtor['cbe']) : '');
		$fiches = $this->decl->getFiches(true);
		if ($mode === 'forms' && $ficheId) {
			$all = $this->decl->getFiches();
			$fiches = isset($all[$ficheId]) ? array($ficheId => $all[$ficheId]) : array();
		}

		if ($mode === 'summary') {
			$pdf->AddPage('L');
			$html = '<h2>' . dol_escape_htmltag($langs->transnoentities('EBTPdfSummaryTitle', $this->decl->year)) . '</h2>';
			$html .= '<p>' . $debtorHtml . '</p>';
			$html .= '<p>' . dol_escape_htmltag($langs->transnoentities('EBTStatus')) . ': ' . dol_escape_htmltag($langs->transnoentities(array('EBTStatusDraft', 'EBTStatusValidated', 'EBTStatusSent')[$this->decl->status])) . ($this->decl->sent_ref !== '' ? ' — ' . dol_escape_htmltag($langs->transnoentities('EBTSentRef')) . ' ' . dol_escape_htmltag($this->decl->sent_ref) : '') . '</p>';
			$html .= '<table border="1" cellpadding="3"><tr style="background-color:#e8e8e8;font-weight:bold;">';
			foreach (array('#', 'EBTBeneficiary', 'EBTIdentifier', 'EBTRubricShort_a', 'EBTRubricShort_b', 'EBTRubricShort_c', 'EBTRubricShort_d', 'EBTTotalE', 'EBTPaidG') as $h) {
				$html .= '<th>' . dol_escape_htmltag($h === '#' ? '#' : $langs->transnoentities($h)) . '</th>';
			}
			$html .= '</tr>';
			$tot = array('a' => 0, 'b' => 0, 'c' => 0, 'd' => 0, 't' => 0, 'p' => 0);
			foreach ($fiches as $f) {
				$d = $this->decl->beneficiaryData($f);
				$name = $d['kind'] === 'person' && trim($d['lastname'] . $d['firstname']) !== '' ? trim($d['lastname'] . ' ' . $d['firstname']) : $d['name'];
				$html .= '<tr><td>' . (int) $f['seq'] . '</td><td>' . dol_escape_htmltag($name) . '</td><td>' . dol_escape_htmltag($this->identifier($d)) . '</td>';
				foreach (array('a', 'b', 'c', 'd') as $r) {
					$html .= '<td align="right">' . self::eur($f['amounts'][$r]) . '</td>';
					$tot[$r] += $f['amounts'][$r];
				}
				$html .= '<td align="right">' . self::eur($f['total']) . '</td><td align="right">' . self::eur($f['amount_paid']) . '</td></tr>';
				$tot['t'] += $f['total'];
				$tot['p'] += (float) $f['amount_paid'];
			}
			$html .= '<tr style="font-weight:bold;"><td colspan="3">' . dol_escape_htmltag($langs->transnoentities('Total')) . ' (' . count($fiches) . ')</td>';
			foreach (array('a', 'b', 'c', 'd', 't', 'p') as $r) {
				$html .= '<td align="right">' . self::eur($tot[$r]) . '</td>';
			}
			$html .= '</tr></table>';
			if ($this->decl->file_hash !== '') {
				$html .= '<p style="font-size:7px;">' . dol_escape_htmltag($this->decl->file_name) . ' — SHA-256 ' . dol_escape_htmltag($this->decl->file_hash) . '</p>';
			}
			$html .= '<p style="font-size:7px;">' . dol_escape_htmltag($langs->transnoentities('EBTDisclaimerShort')) . '</p>';
			$pdf->writeHTML($html, true, false, true, false, '');
		} else {
			foreach ($fiches as $f) {
				$d = $this->decl->beneficiaryData($f);
				$pdf->AddPage('P');
				$name = $d['kind'] === 'person' && trim($d['lastname'] . $d['firstname']) !== '' ? trim($d['lastname'] . ' ' . $d['firstname']) : $d['name'];
				$html = '<h2>' . dol_escape_htmltag($langs->transnoentities('EBTPdfFormTitle', $this->decl->year)) . '</h2>';
				$html .= '<p style="font-size:8px;">' . dol_escape_htmltag($langs->transnoentities('EBTPdfFormCopy')) . '</p>';
				$html .= '<table cellpadding="4" border="1"><tr><td width="50%"><b>' . dol_escape_htmltag($langs->transnoentities('EBTDebtor')) . '</b><br>' . $debtorHtml . '</td>';
				$html .= '<td width="50%"><b>' . dol_escape_htmltag($langs->transnoentities('EBTBeneficiary')) . '</b><br><b>' . dol_escape_htmltag($name) . '</b><br>'
					. dol_escape_htmltag(trim($d['street'] . ' ' . $d['number'] . ($d['box'] !== '' ? ' bte ' . $d['box'] : ''))) . '<br>' . dol_escape_htmltag($d['zip'] . ' ' . $d['town'] . ' ' . $d['country_iso']) . '<br>'
					. dol_escape_htmltag($this->identifier($d)) . ($d['profession'] !== '' ? '<br>' . dol_escape_htmltag($langs->transnoentities('EBTProfession')) . ': ' . dol_escape_htmltag($d['profession']) : '') . '</td></tr></table><br>';
				$html .= '<table cellpadding="4" border="1">';
				$nature = trim((string) $f['nature_c']) !== '' ? $f['nature_c'] : $d['nature_c'];
				foreach (array('a' => '2060', 'b' => '2061', 'c' => '2062', 'd' => '2063') as $r => $zone) {
					$label = $langs->transnoentities('EBTRubric_' . $r) . ($r === 'c' && $nature !== '' ? ' (' . $nature . ')' : '');
					$html .= '<tr><td width="12%">' . $zone . '</td><td width="63%">' . dol_escape_htmltag($label) . '</td><td width="25%" align="right">' . self::eur($f['amounts'][$r]) . '</td></tr>';
				}
				$html .= '<tr style="font-weight:bold;"><td>2064</td><td>' . dol_escape_htmltag($langs->transnoentities('EBTTotalE')) . '</td><td align="right">' . self::eur($f['total']) . '</td></tr>';
				$paidLine = abs((float) $f['amount_paid'] - $f['total']) >= 0.005 ? self::eur($f['amount_paid']) : '—';
				$html .= '<tr><td>2065</td><td>' . dol_escape_htmltag($langs->transnoentities('EBTPaidG')) . '</td><td align="right">' . $paidLine . '</td></tr>';
				$html .= '</table>';
				$html .= '<p>' . dol_escape_htmltag($langs->transnoentities('EBTFicheKey')) . ': ' . dol_escape_htmltag($f['fiche_key']) . ' — ' . dol_escape_htmltag($langs->transnoentities('EBTSeq')) . ' ' . (int) $f['seq'] . '</p>';
				if (trim((string) $f['comment']) !== '') {
					$html .= '<p>' . dol_escape_htmltag($f['comment']) . '</p>';
				}
				$html .= '<p style="font-size:7px;">' . dol_escape_htmltag($langs->transnoentities('EBTDisclaimerShort')) . '</p>';
				$pdf->writeHTML($html, true, false, true, false, '');
			}
			if (empty($fiches)) {
				$pdf->AddPage('P');
				$pdf->writeHTML('<p>' . dol_escape_htmltag($langs->transnoentities('EBTNoFiche')) . '</p>');
			}
		}
		return $pdf->Output('', 'S');
	}
}
