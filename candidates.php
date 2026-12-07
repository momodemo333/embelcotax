<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    candidates.php
 * \ingroup embelcotax
 * \brief   Suppliers with validated invoices in a year and the signals that
 *          help deciding whether they need a 281.50 form. The decision stays
 *          human, supplier by supplier: no form is due when a regular VAT
 *          invoice was issued by a VAT-registered supplier established in
 *          the EU, Norway, Iceland or Liechtenstein (art. 57, al. 3, CIR 92).
 */

$res = 0;
if (!$res && file_exists('../main.inc.php')) {
	$res = @include '../main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

dol_include_once('/embelcotax/class/embelcotaxrepository.class.php');
dol_include_once('/embelcotax/class/embelcotaxbeneficiary.class.php');
dol_include_once('/embelcotax/lib/embelcotax.lib.php');

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('bills', 'companies', 'embelcotax@embelcotax'));

if (!isModEnabled('embelcotax') || !$user->hasRight('embelcotax', 'read')) {
	accessforbidden();
}
embelcotaxRefuseExternal($user);
// null = every third party; otherwise only those the user is sales representative of.
$allowedSocids = embelcotaxAllowedSocids($db, $user);
$canWrite = $user->hasRight('embelcotax', 'write');

$nowYear = (int) dol_print_date(dol_now(), '%Y');
$defaultYear = ((int) dol_print_date(dol_now(), '%m') <= 6) ? $nowYear - 1 : $nowYear;
$year = GETPOSTINT('year') ?: $defaultYear;
$filter = GETPOST('filter', 'aZ09') ?: 'undecided';
$signalsOnly = GETPOSTISSET('sig_sent') ? GETPOSTINT('signals') : 1;
$action = GETPOST('action', 'aZ09');
$self = $_SERVER['PHP_SELF'] . '?year=' . $year . '&filter=' . urlencode($filter) . '&sig_sent=1&signals=' . $signalsOnly;

if (in_array($action, array('setyes', 'setno', 'setundecided'), true) && $canWrite) {
	if (!embelcotaxCheckToken()) {
		accessforbidden($langs->trans('EBTErrorToken'));
	}
	// Only suppliers listed for this year (existing, current entity).
	$repoCheck = new EmbelcotaxRepository($db, $conf->entity);
	$allowed = array_keys($repoCheck->getCandidates($year));
	if ($allowedSocids !== null) {
		$allowed = array_values(array_intersect($allowed, $allowedSocids));
	}
	$socids = array_values(array_intersect(array_map('intval', (array) GETPOST('toselect', 'array')), $allowed));
	$subject = array('setyes' => 'yes', 'setno' => 'no', 'setundecided' => '')[$action];
	$n = EmbelcotaxBeneficiary::setSubject($db, $socids, $subject, $user);
	if ($n >= 0) {
		setEventMessages($langs->trans('EBTDecisionSaved', $n), null, 'mesgs');
	} else {
		setEventMessages($langs->trans('Error'), null, 'errors');
	}
	header('Location: ' . $self);
	exit;
}

$repo = new EmbelcotaxRepository($db, $conf->entity);
$candidates = $repo->getCandidates($year);
if ($allowedSocids !== null) {
	$candidates = array_intersect_key($candidates, array_flip($allowedSocids));
}
$counts = array('undecided' => 0, 'yes' => 0, 'no' => 0, 'all' => count($candidates));
foreach ($candidates as $c) {
	$counts[$c['subject'] === null || $c['subject'] === '' ? 'undecided' : $c['subject']]++;
}
$rows = array_filter($candidates, function ($c) use ($filter, $signalsOnly) {
	$decision = ($c['subject'] === null || $c['subject'] === '') ? 'undecided' : $c['subject'];
	if ($filter !== 'all' && $decision !== $filter) {
		return false;
	}
	if ($signalsOnly && $filter === 'undecided' && empty($c['signals'])) {
		return false;
	}
	return true;
});
uasort($rows, function ($x, $y) {
	return count($y['signals']) - count($x['signals']) ?: $y['total_ht'] <=> $x['total_ht'];
});

llxHeader('', $langs->trans('BelcotaxCandidates'), '', '', 0, 0, '', '', '', 'mod-embelcotax page-candidates');
print load_fiche_titre($langs->trans('EBTCandidatesTitle', $year), '', 'fa-file-invoice-dollar');
print '<div class="info">' . $langs->trans('EBTCandidatesHelp') . '</div>';

print '<form method="GET" action="' . $_SERVER['PHP_SELF'] . '" class="marginbottomonly">';
print $langs->trans('EBTIncomeYear') . ' <select name="year" class="flat">';
for ($y = $nowYear + 1; $y >= $nowYear - 4; $y--) {
	print '<option value="' . $y . '"' . ($y === $year ? ' selected' : '') . '>' . $y . '</option>';
}
print '</select> &nbsp; ' . $langs->trans('EBTDecision') . ' <select name="filter" class="flat">';
foreach (array('undecided', 'yes', 'no', 'all') as $k) {
	print '<option value="' . $k . '"' . ($filter === $k ? ' selected' : '') . '>' . $langs->trans('EBTFilter_' . $k) . ' (' . $counts[$k] . ')</option>';
}
print '</select> &nbsp; <label><input type="checkbox" name="signals" value="1"' . ($signalsOnly ? ' checked' : '') . '> ' . $langs->trans('EBTOnlyWithSignals') . '</label>';
print '<input type="hidden" name="sig_sent" value="1">';
print ' <input type="submit" class="button small" value="' . $langs->trans('Refresh') . '"></form>';

print '<form method="POST" action="' . $self . '">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<div class="div-table-responsive"><table class="noborder centpercent"><tr class="liste_titre">';
print '<th class="center"><input type="checkbox" onclick="jQuery(\'.ebtsel\').prop(\'checked\', this.checked)"></th>';
print '<th>' . $langs->trans('Supplier') . '</th><th>' . $langs->trans('Country') . '</th><th>' . $langs->trans('VATIntra') . '</th>';
print '<th class="right">' . $langs->trans('EBTInvoices') . '</th><th class="right">' . $langs->trans('EBTTotalHT') . '</th><th class="right">' . $langs->trans('EBTMappedHT') . '</th>';
print '<th>' . $langs->trans('EBTSignals') . '</th><th>' . $langs->trans('EBTDecision') . '</th></tr>';
if (empty($rows)) {
	print '<tr class="oddeven"><td colspan="9" class="opacitymedium">' . $langs->trans('EBTNoCandidate') . '</td></tr>';
}
foreach ($rows as $c) {
	print '<tr class="oddeven">';
	print '<td class="center">' . ($canWrite ? '<input type="checkbox" class="ebtsel" name="toselect[]" value="' . (int) $c['socid'] . '">' : '') . '</td>';
	print '<td><a href="' . dol_buildpath('/embelcotax/beneficiary.php', 1) . '?socid=' . (int) $c['socid'] . '">' . dol_escape_htmltag($c['name']) . '</a></td>';
	print '<td>' . dol_escape_htmltag($c['country_code']) . '</td><td>' . dol_escape_htmltag($c['tva_intra']) . '</td>';
	print '<td class="right">' . (int) $c['nb_invoices'] . '</td>';
	print '<td class="right nowraponall' . ($c['above_threshold'] ? '' : ' opacitymedium') . '">' . price($c['total_ht'], 0, $langs, 1, -1, 2) . '</td>';
	print '<td class="right nowraponall">' . ($c['mapped_ht'] != 0 ? price($c['mapped_ht'], 0, $langs, 1, -1, 2) : '') . '</td>';
	print '<td>';
	foreach ($c['signals'] as $s) {
		print '<span class="badge badge-warning" title="' . dol_escape_htmltag($langs->trans('EBTSignalHelp_' . $s)) . '">' . $langs->trans('EBTSignal_' . $s) . '</span> ';
	}
	print '</td>';
	$d = ($c['subject'] === null || $c['subject'] === '') ? 'undecided' : $c['subject'];
	print '<td>' . $langs->trans('EBTFilter_' . $d) . '</td></tr>';
}
print '</table></div>';
if ($canWrite && !empty($rows)) {
	print '<div class="center margintoponly">';
	print '<button type="submit" class="button" name="action" value="setyes">' . $langs->trans('EBTSetYes') . '</button> ';
	print '<button type="submit" class="button" name="action" value="setno">' . $langs->trans('EBTSetNo') . '</button> ';
	print '<button type="submit" class="button button-cancel" name="action" value="setundecided">' . $langs->trans('EBTSetUndecided') . '</button>';
	print '</div>';
}
print '</form>';

llxFooter();
$db->close();
