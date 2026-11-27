<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    beneficiary.php
 * \ingroup embelcotax
 * \brief   "Belcotax" tab of a third party: is the supplier subject to 281.50
 *          forms, its identification (national number, BCE number), default
 *          rubric, profession, completeness checks and forms per year.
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

require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/company.lib.php';
dol_include_once('/embelcotax/class/embelcotaxbeneficiary.class.php');
dol_include_once('/embelcotax/class/embelcotaxchecker.class.php');
dol_include_once('/embelcotax/class/embelcotaxaggregator.class.php');
dol_include_once('/embelcotax/lib/embelcotax.lib.php');

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('companies', 'bills', 'embelcotax@embelcotax'));

$socid = GETPOSTINT('socid');
if (!isModEnabled('embelcotax') || !$user->hasRight('embelcotax', 'read')) {
	accessforbidden();
}
if ($user->socid > 0) {
	accessforbidden();
}
$result = restrictedArea($user, 'societe', $socid, '&societe');
$canWrite = $user->hasRight('embelcotax', 'write');
$sensitive = $user->hasRight('embelcotax', 'sensitive');

$soc = new Societe($db);
if ($soc->fetch($socid) <= 0) {
	accessforbidden();
}
$b = new EmbelcotaxBeneficiary($db);
$b->fetchBySoc($socid);

$action = GETPOST('action', 'aZ09');
$self = $_SERVER['PHP_SELF'] . '?socid=' . $socid;

if ($action === 'save' && $canWrite) {
	if (!embelcotaxCheckToken()) {
		accessforbidden($langs->trans('EBTErrorToken'));
	}
	$errors = array();
	foreach (array('subject', 'kind', 'rubric') as $f) {
		$b->$f = GETPOST($f, 'aZ09');
	}
	$b->only_mapped = GETPOSTINT('only_mapped') ? 1 : 0;
	foreach (array('cbe', 'tin', 'firstname', 'lastname', 'street', 'house_number', 'box', 'profession', 'nature_c', 'note') as $f) {
		$b->$f = trim(GETPOST($f, 'alphanohtml'));
	}
	if ($sensitive && GETPOSTISSET('ssin')) {
		$b->ssin = trim(GETPOST('ssin', 'alphanohtml'));
	}
	if ($b->ssin !== '' && !EmbelcotaxIdentifiers::isValidSsin($b->ssin)) {
		$errors[] = $langs->trans('EBTAnomaly_InvalidSsin');
	}
	if ($b->cbe !== '' && !EmbelcotaxIdentifiers::isValidCbe($b->cbe, $b->effectiveKind($soc) !== 'person')) {
		$errors[] = $langs->trans('EBTAnomaly_InvalidCbe');
	}
	if (empty($errors) && $b->save($user) > 0) {
		setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
		header('Location: ' . $self);
		exit;
	}
	setEventMessages($langs->trans('Error'), $errors ?: array($b->error), 'errors');
	$action = 'edit';
}

$title = $soc->name . ' - Belcotax';
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-embelcotax page-beneficiary');
$head = societe_prepare_head($soc);
print dol_get_fiche_head($head, 'embelcotax', $langs->trans('ThirdParty'), -1, 'company');
$linkback = '<a href="' . DOL_URL_ROOT . '/societe/list.php?restore_lastsearch_values=1">' . $langs->trans('BackToList') . '</a>';
dol_banner_tab($soc, 'socid', $linkback, 1, 'rowid', 'nom');
print '<div class="underbanner clearboth"></div>';

$data = $b->toEntityData($soc);
$anomalies = EmbelcotaxChecker::checkBeneficiary($data);
if ($b->subject === 'yes' && $b->rubric === '' && !$b->only_mapped && !getDolGlobalInt('EMBELCOTAX_ONLY_MAPPED')) {
	$anomalies[] = array('code' => 'DefaultRubricMissing', 'level' => EmbelcotaxChecker::WARNING);
}
$edit = ($action === 'edit' && $canWrite);

print '<div class="info">' . $langs->trans('EBTBeneficiaryHelp') . '</div>';

if ($edit) {
	print '<form method="POST" action="' . $self . '"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="save">';
}
print '<table class="border centpercent tableforfield">';

/**
 * Print a row (value or input).
 *
 * @param string $label       Label
 * @param string $html        Display value (HTML)
 * @param string $input       Input (HTML)
 * @param bool   $edit        Edit mode
 * @param string $help        Help text
 * @return void
 */
function embelcotaxRow($label, $html, $input, $edit, $help = '')
{
	print '<tr><td class="titlefieldcreate">' . $label . ($help !== '' ? ' <span class="opacitymedium small">' . $help . '</span>' : '') . '</td><td>' . ($edit ? $input : $html) . '</td></tr>';
}

/**
 * HTML select.
 *
 * @param string               $name    Name
 * @param array<string,string> $options Options
 * @param string               $value   Selected
 * @return string
 */
function embelcotaxSelect($name, array $options, $value)
{
	$out = '<select name="' . $name . '" class="flat minwidth200">';
	foreach ($options as $k => $l) {
		$out .= '<option value="' . dol_escape_htmltag($k) . '"' . ((string) $k === (string) $value ? ' selected' : '') . '>' . dol_escape_htmltag($l) . '</option>';
	}
	return $out . '</select>';
}

/**
 * Text input.
 *
 * @param string $name        Name
 * @param string $value       Value
 * @param string $placeholder Placeholder
 * @param string $class       CSS
 * @return string
 */
function embelcotaxInput($name, $value, $placeholder = '', $class = 'minwidth300')
{
	return '<input type="text" name="' . $name . '" class="' . $class . '" value="' . dol_escape_htmltag((string) $value) . '" placeholder="' . dol_escape_htmltag((string) $placeholder) . '">';
}

$subjects = array('' => $langs->trans('EBTFilter_undecided'), 'yes' => $langs->trans('EBTSubjectYes'), 'no' => $langs->trans('EBTSubjectNo'));
embelcotaxRow($langs->trans('EBTSubject'), '<b>' . $subjects[$b->subject] . '</b>', embelcotaxSelect('subject', $subjects, $b->subject), $edit, $langs->trans('EBTSubjectHelp'));
$kinds = array('' => $langs->trans('EBTKindAuto', $langs->trans('EBTKind_' . $b->effectiveKind($soc))), 'person' => $langs->trans('EBTKind_person'), 'organisation' => $langs->trans('EBTKind_organisation'));
embelcotaxRow($langs->trans('EBTKind'), $langs->trans('EBTKind_' . $data['kind']) . ($b->kind === '' ? ' <span class="opacitymedium">(' . $langs->trans('EBTDerived') . ')</span>' : ''), embelcotaxSelect('kind', $kinds, $b->kind), $edit);
$rubrics = array('' => $langs->trans('EBTRubricNone'));
foreach (array('a', 'b', 'c', 'd') as $r) {
	$rubrics[$r] = $langs->trans('EBTRubricShort_' . $r) . ' — ' . $langs->trans('EBTRubric_' . $r);
}
embelcotaxRow($langs->trans('EBTDefaultRubric'), dol_escape_htmltag($rubrics[$b->rubric]), embelcotaxSelect('rubric', $rubrics, $b->rubric), $edit, $langs->trans('EBTDefaultRubricHelp'));
embelcotaxRow($langs->trans('EBTOnlyMapped'), yn($b->only_mapped), '<input type="checkbox" name="only_mapped" value="1"' . ($b->only_mapped ? ' checked' : '') . '>', $edit, $langs->trans('EBTOnlyMappedHelp'));

// Identification.
if ($sensitive) {
	embelcotaxRow($langs->trans('EBTSsin'), dol_escape_htmltag(EmbelcotaxIdentifiers::formatSsin($b->ssin)), embelcotaxInput('ssin', EmbelcotaxIdentifiers::formatSsin($b->ssin), '00.00.00-000.00', 'width200'), $edit, $langs->trans('EBTSsinHelp'));
} else {
	embelcotaxRow($langs->trans('EBTSsin'), $b->ssin !== '' ? dol_escape_htmltag(EmbelcotaxIdentifiers::formatSsin($b->ssin, true)) : '', '<span class="opacitymedium">' . ($b->ssin !== '' ? dol_escape_htmltag(EmbelcotaxIdentifiers::formatSsin($b->ssin, true)) . ' — ' : '') . $langs->trans('EBTSsinNoRight') . '</span>', $edit);
}
embelcotaxRow($langs->trans('EBTCbe'), dol_escape_htmltag(EmbelcotaxIdentifiers::formatCbe($data['cbe'])) . ($b->cbe === '' && $data['cbe'] !== '' ? ' <span class="opacitymedium">(' . $langs->trans('EBTDerived') . ')</span>' : ''), embelcotaxInput('cbe', $b->cbe, EmbelcotaxIdentifiers::formatCbe($data['cbe']), 'width200'), $edit, $langs->trans('EBTCbeHelp'));
embelcotaxRow($langs->trans('EBTTin'), dol_escape_htmltag($b->tin), embelcotaxInput('tin', $b->tin, '', 'width200'), $edit, $langs->trans('EBTTinHelp'));
embelcotaxRow($langs->trans('Firstname'), dol_escape_htmltag($b->firstname), embelcotaxInput('firstname', $b->firstname), $edit, $langs->trans('EBTPersonOnly'));
embelcotaxRow($langs->trans('Lastname'), dol_escape_htmltag($b->lastname), embelcotaxInput('lastname', $b->lastname, $soc->name), $edit, $langs->trans('EBTPersonOnly'));
embelcotaxRow($langs->trans('EBTStreet'), dol_escape_htmltag($data['street']) . ($b->street === '' ? ' <span class="opacitymedium">(' . $langs->trans('EBTFromCard') . ')</span>' : ''), embelcotaxInput('street', $b->street, $data['street']), $edit, $langs->trans('EBTStreetHelp'));
embelcotaxRow($langs->trans('EBTHouseNumber') . ' / ' . $langs->trans('EBTBox'), dol_escape_htmltag(trim($b->house_number . ' ' . $b->box)), embelcotaxInput('house_number', $b->house_number, '', 'width75') . ' ' . embelcotaxInput('box', $b->box, '', 'width75'), $edit);
print '<tr><td>' . $langs->trans('Zip') . ' / ' . $langs->trans('Town') . ' / ' . $langs->trans('Country') . '</td><td>' . dol_escape_htmltag($data['zip'] . ' ' . $data['town'] . ' ' . $data['country_iso']) . ' <span class="opacitymedium">(' . $langs->trans('EBTFromCard') . ')</span></td></tr>';
embelcotaxRow($langs->trans('EBTProfession'), dol_escape_htmltag($b->profession), embelcotaxInput('profession', $b->profession), $edit, $langs->trans('EBTProfessionHelp'));
embelcotaxRow($langs->trans('EBTNatureC'), dol_escape_htmltag($b->nature_c), embelcotaxInput('nature_c', $b->nature_c), $edit, $langs->trans('EBTNatureCHelp'));
embelcotaxRow($langs->trans('NotePrivate'), dol_nl2br(dol_escape_htmltag($b->note)), '<textarea name="note" class="quatrevingtpercent" rows="2">' . dol_escape_htmltag($b->note) . '</textarea>', $edit);
print '<tr><td>' . $langs->trans('EBTChecks') . '</td><td>' . (empty($anomalies) ? img_picto('', 'tick') . ' ' . $langs->trans('EBTNoAnomaly') : embelcotaxAnomaliesHtml($anomalies)) . '</td></tr>';
print '</table>';

if ($edit) {
	print '<div class="center margintoponly"><input type="submit" class="button button-save" value="' . $langs->trans('Save') . '"> <a class="button button-cancel" href="' . $self . '">' . $langs->trans('Cancel') . '</a></div></form>';
} elseif ($canWrite) {
	print '<div class="tabsAction"><a class="butAction" href="' . $self . '&action=edit&token=' . newToken() . '">' . $langs->trans('Modify') . '</a></div>';
}

// Forms of this beneficiary.
$sql = "SELECT fi.rowid, d.year, d.status, fi.amount_a, fi.amount_b, fi.amount_c, fi.amount_d, fi.amount_paid, fi.included FROM " . MAIN_DB_PREFIX . "embelcotax_fiche as fi";
$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "embelcotax_declaration as d ON d.rowid = fi.fk_declaration";
$sql .= " WHERE fi.fk_soc = " . (int) $socid . " AND fi.entity = " . (int) $conf->entity . " ORDER BY d.year DESC";
$resql = $db->query($sql);
if ($resql && $db->num_rows($resql) > 0) {
	print '<br>' . load_fiche_titre($langs->trans('EBTFichesOfBeneficiary'), '', '');
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('EBTIncomeYear') . '</th><th>' . $langs->trans('EBTStatus') . '</th><th class="right">' . $langs->trans('EBTTotalE') . '</th><th class="right">' . $langs->trans('EBTPaidG') . '</th><th class="center">' . $langs->trans('EBTIncluded') . '</th></tr>';
	while ($o = $db->fetch_object($resql)) {
		$t = EmbelcotaxAggregator::total(array('a' => $o->amount_a, 'b' => $o->amount_b, 'c' => $o->amount_c, 'd' => $o->amount_d));
		print '<tr class="oddeven"><td><a href="' . dol_buildpath('/embelcotax/fiche.php', 1) . '?id=' . (int) $o->rowid . '">' . (int) $o->year . '</a></td><td>' . embelcotaxStatusBadge((int) $o->status) . '</td>';
		print '<td class="right">' . price($t, 0, $langs, 1, -1, 2) . '</td><td class="right">' . price((float) $o->amount_paid, 0, $langs, 1, -1, 2) . '</td><td class="center">' . yn((int) $o->included) . '</td></tr>';
	}
	print '</table>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
