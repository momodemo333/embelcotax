<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    admin/setup.php
 * \ingroup embelcotax
 * \brief   Setup of emBelcotax: debtor, contact person, computation options,
 *          Belcotax file options, database check.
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
dol_include_once('/embelcotax/lib/embelcotax.lib.php');
dol_include_once('/embelcotax/class/embelcotaxchecker.class.php');
dol_include_once('/embelcotax/class/embelcotaxjsonl.class.php');
dol_include_once('/embelcotax/class/embelcotaxmigrations.class.php');

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('admin', 'companies', 'embelcotax@embelcotax'));
if (!$user->admin && !$user->hasRight('embelcotax', 'setup')) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');

/** Text settings: constant => [label key, help key] */
$textSettings = array(
	'EMBELCOTAX_DEBTOR_NAME' => array('EBTDebtorName', ''),
	'EMBELCOTAX_DEBTOR_CBE' => array('EBTCbe', 'EBTDebtorCbeHelp'),
	'EMBELCOTAX_DEBTOR_SSIN' => array('EBTSsin', 'EBTDebtorSsinHelp'),
	'EMBELCOTAX_DEBTOR_FIRSTNAME' => array('Firstname', 'EBTPersonOnly'),
	'EMBELCOTAX_DEBTOR_LASTNAME' => array('Lastname', 'EBTPersonOnly'),
	'EMBELCOTAX_DEBTOR_STREET' => array('EBTStreet', ''),
	'EMBELCOTAX_DEBTOR_NUMBER' => array('EBTHouseNumber', ''),
	'EMBELCOTAX_DEBTOR_BOX' => array('EBTBox', ''),
	'EMBELCOTAX_DEBTOR_ZIP' => array('Zip', ''),
	'EMBELCOTAX_DEBTOR_TOWN' => array('Town', ''),
	'EMBELCOTAX_DEBTOR_COUNTRY' => array('EBTCountryIso', ''),
	'EMBELCOTAX_CONTACT_FIRSTNAME' => array('Firstname', ''),
	'EMBELCOTAX_CONTACT_LASTNAME' => array('Lastname', ''),
	'EMBELCOTAX_CONTACT_EMAIL' => array('Email', ''),
	'EMBELCOTAX_CONTACT_PHONE' => array('Phone', 'EBTPhoneHelp'),
	'EMBELCOTAX_CONTACT_MOBILE' => array('PhoneMobile', 'EBTPhoneHelp'),
	'EMBELCOTAX_THRESHOLD' => array('EBTThreshold', 'EBTThresholdHelp'),
	'EMBELCOTAX_KEY_PREFIX' => array('EBTKeyPrefix', 'EBTKeyPrefixHelp'),
	'EMBELCOTAX_FICHE_SCHEMA' => array('EBTFicheSchema', 'EBTFicheSchemaHelp'),
	'EMBELCOTAX_COUNTRY_OVERRIDES' => array('EBTCountryOverrides', 'EBTCountryOverridesHelp'),
);
$selectSettings = array(
	'EMBELCOTAX_DEBTOR_KIND' => array('EBTKind', array('organisation' => 'EBTKind_organisation', 'person' => 'EBTKind_person')),
	'EMBELCOTAX_CONTACT_LANG' => array('EBTContactLang', array('fr' => 'Français', 'nl' => 'Nederlands', 'de' => 'Deutsch')),
	'EMBELCOTAX_ONLY_MAPPED' => array('EBTOnlyMapped', array('0' => 'No', '1' => 'Yes')),
	'EMBELCOTAX_MARK_REPLACEMENT' => array('EBTMarkReplacement', array('0' => 'No', '1' => 'Yes')),
);

$resPf = $db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "embelcotax_declaration WHERE entity = " . (int) $conf->entity);
$prefixFrozen = $resPf && (int) $db->fetch_object($resPf)->nb > 0 && getDolGlobalString('EMBELCOTAX_KEY_PREFIX') !== '';
if (in_array($action, array('save', 'repair'), true) && !embelcotaxCheckToken()) {
	accessforbidden($langs->trans('EBTErrorToken'));
}
if ($action === 'save') {
	$error = 0;
	foreach ($textSettings as $name => $def) {
		if ($name === 'EMBELCOTAX_DEBTOR_SSIN' && !$user->admin && !$user->hasRight('embelcotax', 'sensitive')) {
			continue;
		}
		// The key prefix is frozen once a declaration exists: changing it would change every key already sent.
		if ($name === 'EMBELCOTAX_KEY_PREFIX' && $prefixFrozen) {
			continue;
		}
		$v = trim(GETPOST($name, 'alphanohtml'));
		if ($name === 'EMBELCOTAX_THRESHOLD') {
			$v = (string) price2num($v !== '' ? $v : '250');
		}
		if ($name === 'EMBELCOTAX_DEBTOR_COUNTRY') {
			$v = strtoupper($v);
		}
		if ($name === 'EMBELCOTAX_DEBTOR_SSIN') {
			$v = EmbelcotaxIdentifiers::digits($v);
		}
		$res = ($v === '') ? dolibarr_del_const($db, $name, $conf->entity) : dolibarr_set_const($db, $name, $v, 'chaine', 0, '', $conf->entity);
		if ($res < 0) {
			$error++;
		}
	}
	foreach ($selectSettings as $name => $def) {
		$v = GETPOST($name, 'aZ09');
		if (isset($def[1][$v])) {
			dolibarr_set_const($db, $name, $v, 'chaine', 0, '', $conf->entity);
		}
	}
	setEventMessages($error ? $langs->trans('Error') : $langs->trans('SetupSaved'), null, $error ? 'errors' : 'mesgs');
	header('Location: ' . $_SERVER['PHP_SELF']);
	exit;
}
if ($action === 'repair') {
	$r = EmbelcotaxMigrations::createHelper($db)->forceRunAll();
	dolibarr_del_const($db, 'EMBELCOTAX_MIGRATION_FAILED', $conf->entity);
	setEventMessages(empty($r['errors']) ? $langs->trans('EBTRepairOk') : $langs->trans('Error'), $r['errors'], empty($r['errors']) ? 'mesgs' : 'errors');
	header('Location: ' . $_SERVER['PHP_SELF']);
	exit;
}

llxHeader('', $langs->trans('EBTSetup'), '', '', 0, 0, '', '', '', 'mod-embelcotax page-admin-setup');
$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">' . $langs->trans('BackToModuleList') . '</a>';
print load_fiche_titre($langs->trans('EBTSetup'), $linkback, 'title_setup');
print dol_get_fiche_head(embelcotaxAdminPrepareHead(), 'settings', '', -1, '');

print '<div class="info">' . $langs->trans('EBTDisclaimer') . '</div>';

$debtor = embelcotaxGetDebtor();
$contact = embelcotaxGetContact();
$defaults = array(
	'EMBELCOTAX_DEBTOR_NAME' => $debtor['name'], 'EMBELCOTAX_DEBTOR_CBE' => EmbelcotaxIdentifiers::formatCbe($debtor['cbe']),
	'EMBELCOTAX_DEBTOR_STREET' => $debtor['street'], 'EMBELCOTAX_DEBTOR_ZIP' => $debtor['zip'], 'EMBELCOTAX_DEBTOR_TOWN' => $debtor['town'],
	'EMBELCOTAX_DEBTOR_COUNTRY' => $debtor['country_iso'], 'EMBELCOTAX_CONTACT_EMAIL' => $contact['email'], 'EMBELCOTAX_CONTACT_PHONE' => $contact['phone_fixed'],
	'EMBELCOTAX_THRESHOLD' => '250', 'EMBELCOTAX_KEY_PREFIX' => EmbelcotaxIdentifiers::normalizeCbe($debtor['cbe']) !== '' ? embelcotaxGetKeyPrefix() : 'EBT-…', 'EMBELCOTAX_FICHE_SCHEMA' => EmbelcotaxJsonl::DEFAULT_FICHE_SCHEMA,
	'EMBELCOTAX_COUNTRY_OVERRIDES' => 'XK=153',
);

print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="save">';
$sections = array(
	'EBTSectionDebtor' => array('EMBELCOTAX_DEBTOR_KIND', 'EMBELCOTAX_DEBTOR_NAME', 'EMBELCOTAX_DEBTOR_CBE', 'EMBELCOTAX_DEBTOR_SSIN', 'EMBELCOTAX_DEBTOR_FIRSTNAME', 'EMBELCOTAX_DEBTOR_LASTNAME', 'EMBELCOTAX_DEBTOR_STREET', 'EMBELCOTAX_DEBTOR_NUMBER', 'EMBELCOTAX_DEBTOR_BOX', 'EMBELCOTAX_DEBTOR_ZIP', 'EMBELCOTAX_DEBTOR_TOWN', 'EMBELCOTAX_DEBTOR_COUNTRY'),
	'EBTSectionContact' => array('EMBELCOTAX_CONTACT_FIRSTNAME', 'EMBELCOTAX_CONTACT_LASTNAME', 'EMBELCOTAX_CONTACT_EMAIL', 'EMBELCOTAX_CONTACT_LANG', 'EMBELCOTAX_CONTACT_PHONE', 'EMBELCOTAX_CONTACT_MOBILE'),
	'EBTSectionComputation' => array('EMBELCOTAX_THRESHOLD', 'EMBELCOTAX_ONLY_MAPPED'),
	'EBTSectionFile' => array('EMBELCOTAX_KEY_PREFIX', 'EMBELCOTAX_FICHE_SCHEMA', 'EMBELCOTAX_MARK_REPLACEMENT', 'EMBELCOTAX_COUNTRY_OVERRIDES'),
);
foreach ($sections as $title => $names) {
	print '<table class="noborder centpercent"><tr class="liste_titre"><th colspan="2">' . $langs->trans($title) . '</th></tr>';
	if ($title === 'EBTSectionContact') {
		print '<tr class="oddeven"><td colspan="2" class="opacitymedium">' . $langs->trans('EBTSectionContactHelp') . '</td></tr>';
	}
	foreach ($names as $name) {
		if (isset($selectSettings[$name])) {
			list($label, $options) = $selectSettings[$name];
			$cur = getDolGlobalString($name, (string) array_key_first($options));
			print '<tr class="oddeven"><td class="titlefieldcreate">' . $langs->trans($label) . ($name === 'EMBELCOTAX_MARK_REPLACEMENT' ? ' <span class="opacitymedium small">' . $langs->trans('EBTMarkReplacementHelp') . '</span>' : '') . ($name === 'EMBELCOTAX_ONLY_MAPPED' ? ' <span class="opacitymedium small">' . $langs->trans('EBTOnlyMappedGlobalHelp') . '</span>' : '') . '</td><td><select name="' . $name . '" class="flat minwidth200">';
			foreach ($options as $k => $l) {
				print '<option value="' . dol_escape_htmltag((string) $k) . '"' . ((string) $k === $cur ? ' selected' : '') . '>' . dol_escape_htmltag($langs->trans($l)) . '</option>';
			}
			print '</select></td></tr>';
			continue;
		}
		list($label, $help) = $textSettings[$name];
		$val = getDolGlobalString($name);
		if ($name === 'EMBELCOTAX_DEBTOR_SSIN' && $val !== '' && !$user->hasRight('embelcotax', 'sensitive') && !$user->admin) {
			$val = '';
		}
		print '<tr class="oddeven"><td class="titlefieldcreate">' . $langs->trans($label) . ($help !== '' ? ' <span class="opacitymedium small">' . $langs->trans($help) . '</span>' : '') . '</td>';
		$ro = ($name === 'EMBELCOTAX_KEY_PREFIX' && $prefixFrozen) ? ' readonly title="' . dol_escape_htmltag($langs->trans('EBTKeyPrefixFrozen')) . '"' : '';
		print '<td><input type="text" class="minwidth300" name="' . $name . '" value="' . dol_escape_htmltag($val) . '" placeholder="' . dol_escape_htmltag((string) ($defaults[$name] ?? '')) . '"' . $ro . '>' . ($ro !== '' ? ' <span class="opacitymedium small">' . $langs->trans('EBTKeyPrefixFrozen') . '</span>' : '') . '</td></tr>';
	}
	print '</table><br>';
}
print '<div class="center"><input type="submit" class="button button-save" value="' . $langs->trans('Save') . '"></div></form><br>';

// Checks of the debtor and the contact.
$an = array_merge(EmbelcotaxChecker::checkDebtor($debtor), EmbelcotaxChecker::checkContact($contact));
print '<table class="noborder centpercent"><tr class="liste_titre"><th colspan="2">' . $langs->trans('EBTChecks') . '</th></tr>';
print '<tr class="oddeven"><td class="titlefieldcreate">' . $langs->trans('EBTDebtor') . ' / ' . $langs->trans('EBTSectionContact') . '</td><td>' . (empty($an) ? img_picto('', 'tick') . ' ' . $langs->trans('EBTNoAnomaly') : embelcotaxAnomaliesHtml($an)) . '</td></tr>';
print '<tr class="oddeven"><td>' . $langs->trans('EBTKeyPrefix') . '</td><td>' . dol_escape_htmltag(embelcotaxGetKeyPrefix()) . '</td></tr>';

// Database.
$helper = EmbelcotaxMigrations::createHelper($db);
$schema = $helper->verifySchema(EmbelcotaxMigrations::getExpectedSchema());
print '<tr class="oddeven"><td>' . $langs->trans('EBTDatabase') . '</td><td>' . ($schema['ok'] ? img_picto('', 'tick') . ' ' . $langs->trans('EBTDatabaseOk', getDolGlobalString('EMBELCOTAX_DB_VERSION')) : '<span class="error">' . dol_escape_htmltag(json_encode($schema)) . '</span>');
print ' <a class="button small" href="' . $_SERVER['PHP_SELF'] . '?action=repair&token=' . newToken() . '">' . $langs->trans('EBTRepair') . '</a></td></tr>';
$schemaFiles = glob(dol_buildpath('/embelcotax/schemas', 0) . '/*', GLOB_ONLYDIR) ?: array();
print '<tr class="oddeven"><td>' . $langs->trans('EBTSchemasShipped') . '</td><td>' . dol_escape_htmltag(implode(', ', array_map('basename', $schemaFiles))) . ' <span class="opacitymedium small">' . $langs->trans('EBTSchemasShippedHelp') . '</span></td></tr>';
print '</table>';

print dol_get_fiche_end();
llxFooter();
$db->close();
