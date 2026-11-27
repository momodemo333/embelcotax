<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    admin/rules.php
 * \ingroup embelcotax
 * \brief   Rubric of supplier invoice lines by accounting account prefix or
 *          by product/service category.
 */

$res = 0;
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT . '/categories/class/categorie.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';
dol_include_once('/embelcotax/lib/embelcotax.lib.php');
dol_include_once('/embelcotax/class/embelcotaxrepository.class.php');

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('admin', 'categories', 'accountancy', 'embelcotax@embelcotax'));
if (!$user->admin && !$user->hasRight('embelcotax', 'setup')) {
	accessforbidden();
}
$action = GETPOST('action', 'aZ09');

if (in_array($action, array('add', 'delete'), true) && !embelcotaxCheckToken()) {
	accessforbidden($langs->trans('EBTErrorToken'));
}
if ($action === 'add') {
	$type = GETPOST('rule_type', 'aZ09');
	$value = $type === 'category' ? (string) GETPOSTINT('category') : preg_replace('/[^0-9A-Za-z]/', '', GETPOST('account', 'alphanohtml'));
	$rubric = GETPOST('rubric', 'aZ09');
	if (in_array($type, array('account', 'category'), true) && $value !== '' && $value !== '0' && in_array($rubric, array('a', 'b', 'c', 'd'), true)) {
		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "embelcotax_rule (entity, rule_type, rule_value, rubric, date_creation, fk_user_creat) VALUES (";
		$sql .= (int) $conf->entity . ", '" . $db->escape($type) . "', '" . $db->escape($value) . "', '" . $db->escape($rubric) . "', '" . $db->idate(dol_now()) . "', " . (int) $user->id . ")";
		if ($db->query($sql)) {
			setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
		} else {
			setEventMessages($langs->trans('EBTRuleExists'), null, 'errors');
		}
	} else {
		setEventMessages($langs->trans('ErrorFieldRequired', $langs->trans('EBTRule')), null, 'errors');
	}
	header('Location: ' . $_SERVER['PHP_SELF']);
	exit;
}
if ($action === 'delete') {
	$db->query("DELETE FROM " . MAIN_DB_PREFIX . "embelcotax_rule WHERE rowid = " . GETPOSTINT('rid') . " AND entity = " . (int) $conf->entity);
	header('Location: ' . $_SERVER['PHP_SELF']);
	exit;
}

$form = new Form($db);
llxHeader('', $langs->trans('EBTSetup'), '', '', 0, 0, '', '', '', 'mod-embelcotax page-admin-rules');
$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">' . $langs->trans('BackToModuleList') . '</a>';
print load_fiche_titre($langs->trans('EBTSetup'), $linkback, 'title_setup');
print dol_get_fiche_head(embelcotaxAdminPrepareHead(), 'rules', '', -1, '');
print '<div class="info">' . $langs->trans('EBTRulesHelp') . '</div>';

$repo = new EmbelcotaxRepository($db, $conf->entity);
$rules = $repo->getRules() ?: array('account' => array(), 'category' => array(), 'rows' => array());
$cat = new Categorie($db);
$rubrics = array();
foreach (array('a', 'b', 'c', 'd') as $r) {
	$rubrics[$r] = $langs->trans('EBTRubricShort_' . $r) . ' — ' . $langs->trans('EBTRubric_' . $r);
}

print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Type') . '</th><th>' . $langs->trans('Value') . '</th><th>' . $langs->trans('EBTRubric') . '</th><th></th></tr>';
if (empty($rules['rows'])) {
	print '<tr class="oddeven"><td colspan="4" class="opacitymedium">' . $langs->trans('None') . '</td></tr>';
}
foreach ($rules['rows'] as $r) {
	$label = dol_escape_htmltag($r->rule_value);
	if ($r->rule_type === 'category' && $cat->fetch((int) $r->rule_value) > 0) {
		$label = dol_escape_htmltag($cat->label);
	}
	print '<tr class="oddeven"><td>' . $langs->trans('EBTRuleType_' . $r->rule_type) . '</td><td>' . $label . '</td><td>' . dol_escape_htmltag($rubrics[$r->rubric] ?? $r->rubric) . '</td>';
	print '<td class="right"><a href="' . $_SERVER['PHP_SELF'] . '?action=delete&rid=' . (int) $r->rowid . '&token=' . newToken() . '">' . img_delete() . '</a></td></tr>';
}
print '</table><br>';

print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="add">';
print '<table class="noborder centpercent"><tr class="liste_titre"><th colspan="2">' . $langs->trans('EBTAddRule') . '</th></tr>';
print '<tr class="oddeven"><td class="titlefieldcreate"><label><input type="radio" name="rule_type" value="account" checked> ' . $langs->trans('EBTRuleType_account') . '</label></td><td><input type="text" name="account" class="width150" placeholder="6132"> <span class="opacitymedium small">' . $langs->trans('EBTAccountPrefixHelp') . '</span></td></tr>';
$cats = $form->select_all_categories(Categorie::TYPE_PRODUCT, '', 'category', 64, 0, 1);
print '<tr class="oddeven"><td><label><input type="radio" name="rule_type" value="category"> ' . $langs->trans('EBTRuleType_category') . '</label></td><td>' . $form->selectarray('category', is_array($cats) ? $cats : array(), '', 1, 0, 0, '', 0, 0, 0, '', 'minwidth300') . '</td></tr>';
print '<tr class="oddeven"><td>' . $langs->trans('EBTRubric') . '</td><td>' . $form->selectarray('rubric', $rubrics, 'b', 0, 0, 0, '', 0, 0, 0, '', 'minwidth300') . '</td></tr>';
print '</table><div class="center margintoponly"><input type="submit" class="button" value="' . $langs->trans('Add') . '"></div></form>';

print dol_get_fiche_end();
llxFooter();
$db->close();
