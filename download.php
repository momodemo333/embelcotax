<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    download.php
 * \ingroup embelcotax
 * \brief   Downloads of a declaration: Belcotax JSON Lines file (full or
 *          corrective), CSV, PDF summary, PDF forms.
 */

if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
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

dol_include_once('/embelcotax/class/embelcotaxexport.class.php');

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

if (!isModEnabled('embelcotax') || !$user->hasRight('embelcotax', 'read')) {
	accessforbidden();
}
$langs->loadLangs(array('main', 'embelcotax@embelcotax'));
embelcotaxRefuseExternal($user);
$allowedSocids = embelcotaxAllowedSocids($db, $user);

$decl = new EmbelcotaxDeclaration($db);
if ($decl->fetch(GETPOSTINT('id')) <= 0) {
	accessforbidden();
}
$type = GETPOST('type', 'aZ09');
$base = 'belcotax-28150-' . $decl->year;

/**
 * Send content to the browser.
 *
 * @param string $content  Content
 * @param string $filename File name
 * @param string $mime     MIME type
 * @return void
 */
function embelcotaxSend($content, $filename, $mime)
{
	header('Content-Type: ' . $mime);
	header('Content-Disposition: attachment; filename="' . basename($filename) . '"');
	header('Content-Length: ' . strlen($content));
	header('Cache-Control: private, no-store');
	header('X-Content-Type-Options: nosniff');
	print $content;
}

if ($type === 'jsonl' || $type === 'correction') {
	// The file holds national numbers in clear: "declare" and "sensitive data" are both required.
	if (!embelcotaxCanGetFiles($user)) {
		accessforbidden($langs->trans('EBTFilesNeedRights'));
	}
	$name = $type === 'jsonl' ? $decl->file_name : $decl->file_corrective;
	$file = embelcotaxOutputDir() . '/' . $decl->year . '/' . basename((string) $name);
	if ($name === '' || !is_file($file)) {
		accessforbidden($langs->trans('FileNotFound'));
	}
	$decl->log($user, 'download', basename($name));
	embelcotaxSend((string) file_get_contents($file), $name, 'application/jsonl; charset=utf-8');
} elseif ($type === 'csv') {
	// Every beneficiary of the year: only for a user who may see all third parties.
	if ($allowedSocids !== null) {
		accessforbidden($langs->trans('EBTNeedAllThirdParties'));
	}
	$export = new EmbelcotaxExport($decl, $user->hasRight('embelcotax', 'sensitive'));
	embelcotaxSend($export->csv(), $base . '.csv', 'text/csv; charset=utf-8');
} elseif ($type === 'pdfsummary' || $type === 'pdfforms') {
	$export = new EmbelcotaxExport($decl, $user->hasRight('embelcotax', 'sensitive'));
	$fiche = GETPOSTINT('fiche') ?: null;
	if ($fiche) {
		// One form: same restriction as the form page and the third party card.
		$resf = $db->query("SELECT fk_soc FROM " . MAIN_DB_PREFIX . "embelcotax_fiche WHERE rowid = " . (int) $fiche . " AND fk_declaration = " . (int) $decl->id . " AND entity = " . (int) $conf->entity);
		$objf = $resf ? $db->fetch_object($resf) : null;
		if (!$objf) {
			accessforbidden($langs->trans('EBTErrorFicheNotFound'));
		}
		restrictedArea($user, 'societe', (int) $objf->fk_soc, '&societe');
	} elseif ($allowedSocids !== null) {
		accessforbidden($langs->trans('EBTNeedAllThirdParties'));
	}
	$content = $export->pdf($type === 'pdfsummary' ? 'summary' : 'forms', $fiche);
	embelcotaxSend($content, $base . ($type === 'pdfsummary' ? '-summary' : '-forms' . ($fiche ? '-' . $fiche : '')) . '.pdf', 'application/pdf');
} else {
	accessforbidden();
}
$db->close();
