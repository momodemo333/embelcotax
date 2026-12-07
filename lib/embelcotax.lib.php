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
 * \file    lib/embelcotax.lib.php
 * \ingroup embelcotax
 * \brief   Settings, tabs and display helpers of emBelcotax.
 */

dol_include_once('/embelcotax/class/embelcotaxidentifiers.class.php');

/**
 * Tabs of the setup pages.
 *
 * @return array<int,array<int,string>>
 */
function embelcotaxAdminPrepareHead()
{
	global $langs;
	$h = 0;
	$head = array();
	$head[$h][0] = dol_buildpath('/embelcotax/admin/setup.php', 1);
	$head[$h][1] = $langs->trans('Settings');
	$head[$h][2] = 'settings';
	$h++;
	$head[$h][0] = dol_buildpath('/embelcotax/admin/rules.php', 1);
	$head[$h][1] = $langs->trans('EBTRules');
	$head[$h][2] = 'rules';
	$h++;
	$head[$h][0] = dol_buildpath('/embelcotax/admin/about.php', 1);
	$head[$h][1] = $langs->trans('About');
	$head[$h][2] = 'about';
	$h++;
	return $head;
}

/**
 * Data of the debtor (the company that files), from the setup with the
 * company information as default.
 *
 * @return array<string,string>
 */
function embelcotaxGetDebtor()
{
	global $mysoc;
	$vat = is_object($mysoc) ? (string) $mysoc->tva_intra : getDolGlobalString('MAIN_INFO_TVAINTRA');
	$defaultCbe = EmbelcotaxIdentifiers::cbeFromVat($vat);
	if ($defaultCbe === '' && is_object($mysoc)) {
		$defaultCbe = EmbelcotaxIdentifiers::normalizeCbe((string) $mysoc->idprof1);
	}
	$address = is_object($mysoc) ? trim(str_replace(array("\r\n", "\n", "\r"), ' ', (string) $mysoc->address)) : '';
	return array(
		'kind' => getDolGlobalString('EMBELCOTAX_DEBTOR_KIND', 'organisation'),
		'name' => getDolGlobalString('EMBELCOTAX_DEBTOR_NAME', is_object($mysoc) ? (string) $mysoc->name : ''),
		'cbe' => getDolGlobalString('EMBELCOTAX_DEBTOR_CBE', $defaultCbe),
		'ssin' => getDolGlobalString('EMBELCOTAX_DEBTOR_SSIN'),
		'firstname' => getDolGlobalString('EMBELCOTAX_DEBTOR_FIRSTNAME'),
		'lastname' => getDolGlobalString('EMBELCOTAX_DEBTOR_LASTNAME'),
		'street' => getDolGlobalString('EMBELCOTAX_DEBTOR_STREET', $address),
		'number' => getDolGlobalString('EMBELCOTAX_DEBTOR_NUMBER'),
		'box' => getDolGlobalString('EMBELCOTAX_DEBTOR_BOX'),
		'zip' => getDolGlobalString('EMBELCOTAX_DEBTOR_ZIP', is_object($mysoc) ? (string) $mysoc->zip : ''),
		'town' => getDolGlobalString('EMBELCOTAX_DEBTOR_TOWN', is_object($mysoc) ? (string) $mysoc->town : ''),
		'country_iso' => getDolGlobalString('EMBELCOTAX_DEBTOR_COUNTRY', is_object($mysoc) ? (string) $mysoc->country_code : 'BE'),
		'country_overrides' => getDolGlobalString('EMBELCOTAX_COUNTRY_OVERRIDES'),
	);
}

/**
 * Contact person of the sender, from the setup.
 *
 * @return array<string,string>
 */
function embelcotaxGetContact()
{
	global $mysoc;
	return array(
		'firstname' => getDolGlobalString('EMBELCOTAX_CONTACT_FIRSTNAME'),
		'lastname' => getDolGlobalString('EMBELCOTAX_CONTACT_LASTNAME'),
		'email' => getDolGlobalString('EMBELCOTAX_CONTACT_EMAIL', is_object($mysoc) ? (string) $mysoc->email : ''),
		'lang' => getDolGlobalString('EMBELCOTAX_CONTACT_LANG', 'fr'),
		'phone_fixed' => getDolGlobalString('EMBELCOTAX_CONTACT_PHONE', is_object($mysoc) ? (string) $mysoc->phone : ''),
		'phone_mobile' => getDolGlobalString('EMBELCOTAX_CONTACT_MOBILE'),
	);
}

/**
 * Key prefix of the Belcotax documents (unique per sender). Default:
 * "EBT-<BCE number of the debtor>"; without BCE number, a random identifier
 * (never the national number of the debtor, which is sensitive data). The
 * prefix is frozen by embelcotaxFreezeKeyPrefix() when the first declaration
 * is created, since changing it would break the link with forms already sent.
 *
 * @return string
 */
function embelcotaxGetKeyPrefix()
{
	$p = getDolGlobalString('EMBELCOTAX_KEY_PREFIX');
	if ($p !== '') {
		return $p;
	}
	$d = embelcotaxGetDebtor();
	$id = EmbelcotaxIdentifiers::normalizeCbe($d['cbe']);
	if ($id !== '') {
		return 'EBT-' . $id;
	}
	static $random = null;
	if ($random === null) {
		$random = 'EBT-' . substr(bin2hex(random_bytes(8)), 0, 12);
	}
	return $random;
}

/**
 * Store the key prefix in the setup if it is not set yet.
 *
 * @param DoliDB $db Database handler
 * @return string Prefix
 */
function embelcotaxFreezeKeyPrefix($db)
{
	global $conf;
	$p = embelcotaxGetKeyPrefix();
	if (getDolGlobalString('EMBELCOTAX_KEY_PREFIX') === '') {
		if (!function_exists('dolibarr_set_const')) {
			require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
		}
		dolibarr_set_const($db, 'EMBELCOTAX_KEY_PREFIX', $p, 'chaine', 0, 'Key prefix of the Belcotax documents (frozen at the first declaration)', $conf->entity);
	}
	return $p;
}

/**
 * Check the anti-CSRF token of an action sent by GET or POST.
 *
 * @return bool
 */
function embelcotaxCheckToken()
{
	$t = (string) GETPOST('token', 'alpha');
	return $t !== '' && currentToken() !== '' && hash_equals(currentToken(), $t);
}

/**
 * Can the user download the Belcotax files (they hold national numbers in clear)?
 *
 * @param User $user User
 * @return bool
 */
function embelcotaxCanGetFiles($user)
{
	return $user->hasRight('embelcotax', 'declare') && $user->hasRight('embelcotax', 'sensitive');
}

/**
 * Translated label of a rubric.
 *
 * @param string $rubric a, b, c or d
 * @return string
 */
function embelcotaxRubricLabel($rubric)
{
	global $langs;
	return $rubric !== '' ? $langs->trans('EBTRubric_' . $rubric) : '';
}

/**
 * Status badge of a declaration.
 *
 * @param int $status Status
 * @return string HTML
 */
function embelcotaxStatusBadge($status)
{
	global $langs;
	$map = array(0 => array('EBTStatusDraft', 'status0'), 1 => array('EBTStatusValidated', 'status4'), 2 => array('EBTStatusSent', 'status6'));
	$s = $map[(int) $status] ?? $map[0];
	return dolGetStatus($langs->trans($s[0]), $langs->trans($s[0]), '', $s[1], 1);
}

/**
 * Anomaly list as HTML badges.
 *
 * @param array<int,array{code:string,level:string}> $anomalies Anomalies
 * @return string HTML
 */
function embelcotaxAnomaliesHtml(array $anomalies)
{
	global $langs;
	$out = array();
	foreach ($anomalies as $a) {
		$cls = $a['level'] === 'error' ? 'badge badge-danger' : 'badge badge-warning';
		$out[] = '<span class="' . $cls . '" title="' . dol_escape_htmltag($langs->trans('EBTAnomalyHelp_' . $a['code'])) . '">' . dol_escape_htmltag($langs->trans('EBTAnomaly_' . $a['code'])) . '</span>';
	}
	return implode(' ', $out);
}

/**
 * Directory of the Belcotax files of the current entity. It is outside the
 * module output directory on purpose: Dolibarr serves any file of a module
 * output directory through document.php to users holding the "read"
 * permission, and these files contain national numbers in clear.
 *
 * @return string
 */
function embelcotaxOutputDir()
{
	global $conf;
	return DOL_DATA_ROOT . ((int) $conf->entity > 1 ? '/' . (int) $conf->entity : '') . '/embelcotax_private';
}

/**
 * The pages of the module are accounting pages of the company: never for an
 * external user (portal account attached to a third party).
 *
 * @param User $user User
 * @return void
 */
function embelcotaxRefuseExternal($user)
{
	if (!empty($user->socid)) {
		accessforbidden();
	}
}

/**
 * Third parties the user may see.
 *
 * @param DoliDB $db   Database handler
 * @param User   $user User
 * @return int[]|null  null = all third parties; otherwise the ids of the
 *                     third parties he is sales representative of
 */
function embelcotaxAllowedSocids($db, $user)
{
	if (empty($user->socid) && $user->hasRight('societe', 'client', 'voir')) {
		return null;
	}
	$ids = array();
	$resql = $db->query("SELECT fk_soc FROM " . MAIN_DB_PREFIX . "societe_commerciaux WHERE fk_user = " . (int) $user->id);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$ids[] = (int) $obj->fk_soc;
	}
	return $ids;
}
