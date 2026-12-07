<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    fiche.php
 * \ingroup embelcotax
 * \brief   One 281.50 form: computed and declared amounts, traced manual
 *          adjustment, inclusion, supplier invoice lines behind the amounts.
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

dol_include_once('/embelcotax/class/embelcotaxdeclaration.class.php');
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
$canWrite = $user->hasRight('embelcotax', 'write');
$sensitive = $user->hasRight('embelcotax', 'sensitive');

$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');

$res = $db->query("SELECT fk_declaration FROM " . MAIN_DB_PREFIX . "embelcotax_fiche WHERE rowid = " . (int) $id . " AND entity = " . (int) $conf->entity);
$obj = $res ? $db->fetch_object($res) : null;
if (!$obj) {
	accessforbidden($langs->trans('EBTErrorFicheNotFound'));
}
$decl = new EmbelcotaxDeclaration($db);
$decl->fetch((int) $obj->fk_declaration);
$self = $_SERVER['PHP_SELF'] . '?id=' . $id;
$ficheSoc = (int) $db->fetch_object($db->query("SELECT fk_soc FROM " . MAIN_DB_PREFIX . "embelcotax_fiche WHERE rowid = " . (int) $id))->fk_soc;
// Same restriction as the third party card (e.g. sales representatives limited to their third parties).
restrictedArea($user, 'societe', $ficheSoc, '&societe');
if (in_array($action, array('adjust', 'reset'), true) && !embelcotaxCheckToken()) {
	accessforbidden($langs->trans('EBTErrorToken'));
}

if ($action === 'adjust' && $canWrite && $decl->status === 0) {
	$values = array(
		'a' => GETPOST('amount_a', 'alpha'), 'b' => GETPOST('amount_b', 'alpha'), 'c' => GETPOST('amount_c', 'alpha'), 'd' => GETPOST('amount_d', 'alpha'),
		'paid' => GETPOST('amount_paid', 'alpha'),
		'nature_c' => GETPOST('nature_c', 'alphanohtml'), 'comment' => GETPOST('comment', 'alphanohtml'),
		'include_mode' => GETPOST('include_mode', 'aZ09'),
	);
	$r = $decl->adjustFiche($user, $id, $values, GETPOST('adjust_note', 'alphanohtml'));
	if ($r > 0) {
		setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
	} elseif ($r < 0) {
		setEventMessages($langs->trans($decl->error), null, 'errors');
	}
	header('Location: ' . $self);
	exit;
}
if ($action === 'reset' && $canWrite && $decl->status === 0) {
	if ($decl->resetFiche($user, $id) < 0) {
		setEventMessages($langs->trans($decl->error ?: 'Error'), null, 'errors');
	} else {
		setEventMessages($langs->trans('EBTResetDone'), null, 'mesgs');
	}
	header('Location: ' . $self);
	exit;
}

$f = $decl->getFiche($id);
$data = $decl->beneficiaryData($f);

llxHeader('', $langs->trans('EBTFiche') . ' ' . $f['soc_name'], '', '', 0, 0, '', '', '', 'mod-embelcotax page-fiche');
$back = '<a href="' . dol_buildpath('/embelcotax/index.php', 1) . '?year=' . $decl->year . '">' . $langs->trans('BackToList') . '</a>';
print load_fiche_titre($langs->trans('EBTFicheTitle', $decl->year) . ' — ' . dol_escape_htmltag((string) $f['soc_name']), $back, 'fa-file-invoice-dollar');

print '<div class="fichecenter"><div class="fichehalfleft">';
print '<table class="border centpercent tableforfield">';
print '<tr><td class="titlefield">' . $langs->trans('EBTBeneficiary') . '</td><td><a href="' . DOL_URL_ROOT . '/societe/card.php?socid=' . (int) $f['fk_soc'] . '">' . dol_escape_htmltag((string) $f['soc_name']) . '</a>';
print ' — <a href="' . dol_buildpath('/embelcotax/beneficiary.php', 1) . '?socid=' . (int) $f['fk_soc'] . '">' . $langs->trans('EBTBelcotaxData') . '</a></td></tr>';
print '<tr><td>' . $langs->trans('EBTKind') . '</td><td>' . $langs->trans('EBTKind_' . $data['kind']) . '</td></tr>';
if ($data['ssin'] !== '') {
	print '<tr><td>' . $langs->trans('EBTSsin') . '</td><td>' . dol_escape_htmltag(EmbelcotaxIdentifiers::formatSsin($data['ssin'], !$sensitive)) . '</td></tr>';
}
if ($data['cbe'] !== '') {
	print '<tr><td>' . $langs->trans('EBTCbe') . '</td><td>' . dol_escape_htmltag(EmbelcotaxIdentifiers::formatCbe($data['cbe'])) . '</td></tr>';
}
print '<tr><td>' . $langs->trans('Address') . '</td><td>' . dol_escape_htmltag(trim($data['street'] . ' ' . $data['number'] . ' ' . $data['box'])) . ', ' . dol_escape_htmltag($data['zip'] . ' ' . $data['town'] . ' ' . $data['country_iso']) . '</td></tr>';
print '<tr><td>' . $langs->trans('EBTFicheKey') . '</td><td>' . dol_escape_htmltag((string) $f['fiche_key']) . ' — ' . $langs->trans('EBTSeq') . ' ' . (int) $f['seq'] . '</td></tr>';
print '<tr><td>' . $langs->trans('EBTChecks') . '</td><td>' . embelcotaxAnomaliesHtml($f['anomalies']) . '</td></tr>';
print '</table></div><div class="fichehalfright">';

// Amounts: computed vs declared.
$editable = $canWrite && $decl->status === 0;
if ($editable) {
	print '<form method="POST" action="' . $self . '"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="adjust">';
}
print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('EBTRubric') . '</th><th class="right">' . $langs->trans('EBTComputedAmount') . '</th><th class="right">' . $langs->trans('EBTDeclaredAmount') . '</th></tr>';
foreach (array('a' => '2060', 'b' => '2061', 'c' => '2062', 'd' => '2063') as $r => $zone) {
	print '<tr class="oddeven"><td>' . $zone . ' ' . $langs->trans('EBTRubric_' . $r) . '</td><td class="right">' . price((float) $f['computed_' . $r], 0, $langs, 1, -1, 2) . '</td><td class="right">';
	print $editable ? '<input type="text" name="amount_' . $r . '" class="right width100" value="' . price2num($f['amounts'][$r]) . '">' : price($f['amounts'][$r], 0, $langs, 1, -1, 2);
	print '</td></tr>';
}
print '<tr class="oddeven"><td><b>2064 ' . $langs->trans('EBTTotalE') . '</b></td><td class="right">' . price(EmbelcotaxAggregator::total(array('a' => $f['computed_a'], 'b' => $f['computed_b'], 'c' => $f['computed_c'], 'd' => $f['computed_d'])), 0, $langs, 1, -1, 2) . '</td><td class="right"><b>' . price($f['total'], 0, $langs, 1, -1, 2) . '</b></td></tr>';
print '<tr class="oddeven"><td>2065 ' . $langs->trans('EBTPaidG') . '</td><td class="right">' . price((float) $f['computed_paid'], 0, $langs, 1, -1, 2) . '</td><td class="right">';
print $editable ? '<input type="text" name="amount_paid" class="right width100" value="' . price2num($f['amount_paid']) . '">' : price((float) $f['amount_paid'], 0, $langs, 1, -1, 2);
print '</td></tr>';
$nature = trim((string) $f['nature_c']) !== '' ? (string) $f['nature_c'] : '';
print '<tr class="oddeven"><td>2103 ' . $langs->trans('EBTNatureC') . '</td><td colspan="2">' . ($editable ? '<input type="text" name="nature_c" class="minwidth300" value="' . dol_escape_htmltag($nature) . '" placeholder="' . dol_escape_htmltag($data['nature_c']) . '">' : dol_escape_htmltag($nature !== '' ? $nature : $data['nature_c'])) . '</td></tr>';
print '<tr class="oddeven"><td>2099 ' . $langs->trans('EBTComment') . '</td><td colspan="2">' . ($editable ? '<input type="text" name="comment" class="minwidth300" maxlength="255" value="' . dol_escape_htmltag((string) $f['comment']) . '">' : dol_escape_htmltag((string) $f['comment'])) . '</td></tr>';
print '<tr class="oddeven"><td>' . $langs->trans('EBTIncludeMode') . '</td><td colspan="2">';
if ($editable) {
	print '<select name="include_mode" class="flat">';
	foreach (array('auto', 'force', 'exclude') as $m) {
		print '<option value="' . $m . '"' . ($f['include_mode'] === $m ? ' selected' : '') . '>' . $langs->trans('EBTMode_' . $m) . '</option>';
	}
	print '</select>';
} else {
	print $langs->trans('EBTMode_' . $f['include_mode']);
}
print ' — ' . ((int) $f['included'] ? $langs->trans('EBTIncludedYes') : $langs->trans('EBTIncludedNo')) . '</td></tr>';
if ($editable) {
	print '<tr class="oddeven"><td>' . $langs->trans('EBTAdjustNote') . '</td><td colspan="2"><input type="text" name="adjust_note" class="minwidth300" value="" placeholder="' . dol_escape_htmltag($langs->trans('EBTAdjustNotePlaceholder')) . '"></td></tr>';
}
print '</table>';
if ((int) $f['manual']) {
	print '<div class="warning">' . $langs->trans('EBTManualInfo', dol_print_date($db->jdate($f['date_adjust']), 'dayhour')) . ' ' . dol_escape_htmltag((string) $f['adjust_note']) . '</div>';
}
if ($editable) {
	print '<div class="center margintoponly"><input type="submit" class="button" value="' . $langs->trans('Save') . '">';
	if ((int) $f['manual']) {
		print ' <a class="button button-cancel" href="' . $self . '&action=reset&token=' . newToken() . '">' . $langs->trans('EBTResetToComputed') . '</a>';
	}
	print '</div></form>';
}
print '</div></div><div class="clearboth"></div>';

// Lines behind the computed amounts.
$lines = (array) json_decode((string) $f['lines_json'], true);
print '<br>' . load_fiche_titre($langs->trans('EBTSourceLines'), '', '');
print '<div class="div-table-responsive"><table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Invoice') . '</th><th>' . $langs->trans('Date') . '</th><th>' . $langs->trans('Description') . '</th><th>' . $langs->trans('EBTRubric') . '</th><th class="right">' . $langs->trans('Amount') . '</th></tr>';
if (empty($lines)) {
	print '<tr class="oddeven"><td colspan="5" class="opacitymedium">' . $langs->trans('None') . '</td></tr>';
}
foreach ($lines as $l) {
	print '<tr class="oddeven"><td><a href="' . DOL_URL_ROOT . '/fourn/facture/card.php?facid=' . (int) $l['i'] . '">' . dol_escape_htmltag((string) $l['r']) . '</a>' . ((int) $l['t'] === 2 ? ' <span class="opacitymedium">(' . $langs->trans('CreditNote') . ')</span>' : '') . '</td>';
	print '<td>' . dol_print_date((int) $l['d'], 'day') . '</td><td>' . dol_escape_htmltag((string) $l['l']) . '</td><td>' . $langs->trans('EBTRubricShort_' . $l['ru']) . '</td><td class="right nowraponall">' . price((float) $l['a'], 0, $langs, 1, -1, 2) . '</td></tr>';
}
print '</table></div>';
print '<span class="opacitymedium small">' . $langs->trans('EBTSourceLinesHelp') . '</span>';

// History of this form.
$logs = $decl->getLogs($id);
if (!empty($logs)) {
	print '<br><br>' . load_fiche_titre($langs->trans('EBTHistory'), '', '');
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Date') . '</th><th>' . $langs->trans('User') . '</th><th>' . $langs->trans('Action') . '</th><th>' . $langs->trans('Description') . '</th></tr>';
	foreach ($logs as $l) {
		print '<tr class="oddeven"><td class="nowraponall">' . dol_print_date($l->datec, 'dayhour') . '</td><td>' . dol_escape_htmltag((string) $l->login) . '</td><td>' . $langs->trans('EBTLog_' . $l->action) . '</td><td>' . dol_escape_htmltag((string) $l->message) . '</td></tr>';
	}
	print '</table>';
}
print '<div class="tabsAction"><a class="butAction" href="' . dol_buildpath('/embelcotax/download.php', 1) . '?id=' . $decl->id . '&type=pdfforms&fiche=' . (int) $id . '">' . img_picto('', 'pdf', 'class="pictofixedwidth"') . $langs->trans('EBTPdfForm') . '</a></div>';

llxFooter();
$db->close();
