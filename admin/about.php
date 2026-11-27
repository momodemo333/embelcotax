<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    admin/about.php
 * \ingroup embelcotax
 * \brief   About emBelcotax: version, official sources, disclaimer.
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

dol_include_once('/embelcotax/core/modules/modEmbelcotax.class.php');
dol_include_once('/embelcotax/lib/embelcotax.lib.php');

/**
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('admin', 'embelcotax@embelcotax'));
if (!$user->admin && !$user->hasRight('embelcotax', 'setup')) {
	accessforbidden();
}
$mod = new modEmbelcotax($db);

llxHeader('', $langs->trans('About'), '', '', 0, 0, '', '', '', 'mod-embelcotax page-admin-about');
$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">' . $langs->trans('BackToModuleList') . '</a>';
print load_fiche_titre($langs->trans('EBTSetup'), $linkback, 'title_setup');
print dol_get_fiche_head(embelcotaxAdminPrepareHead(), 'about', '', -1, '');

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th colspan="2">emBelcotax</th></tr>';
print '<tr class="oddeven"><td class="titlefield">' . $langs->trans('Version') . '</td><td><strong>' . dol_escape_htmltag($mod->version) . '</strong></td></tr>';
print '<tr class="oddeven"><td>' . $langs->trans('Publisher') . '</td><td>' . dol_escape_htmltag($mod->editor_name) . ' — <a href="' . dol_escape_htmltag($mod->editor_url) . '" target="_blank" rel="noopener noreferrer">' . dol_escape_htmltag($mod->editor_url) . '</a></td></tr>';
print '<tr class="oddeven"><td>' . $langs->trans('License') . '</td><td>GPL-3.0-or-later — <a href="https://github.com/momodemo333/embelcotax" target="_blank" rel="noopener noreferrer">github.com/momodemo333/embelcotax</a></td></tr>';
print '</table><br>';

print '<div class="warning">' . $langs->trans('EBTDisclaimer') . '</div>';

print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('EBTSources') . '</th></tr><tr class="oddeven"><td><ul>';
$links = array(
	'https://finances.belgium.be/fr/E-services/Belcotaxonweb' => 'SPF Finances — Belcotax-on-web',
	'https://finances.belgium.be/fr/E-services/Belcotaxonweb/nouvelle-version-2027' => 'Belcotax-on-web 2.0 (JSON Lines, revenus 2026)',
	'https://finances.belgium.be/fr/E-services/Belcotaxonweb/documentation-technique' => 'Documentation technique (schémas JSON, exemples)',
	'https://finances.belgium.be/fr/E-services/Belcotaxonweb/documentation-technique/faq-bow-2' => 'FAQ BOW 2.0',
	'https://finances.belgium.be/fr/entreprises/personnel_et_remuneration/avis_aux_debiteurs' => 'Avis aux débiteurs — fiche 281.50',
	'https://finances.belgium.be/fr/E-services/Belcotaxonweb/delais-de-rentree-des-fiches' => 'Délais de rentrée des fiches',
);
foreach ($links as $url => $label) {
	print '<li><a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . dol_escape_htmltag($label) . '</a></li>';
}
print '</ul>' . $langs->trans('EBTSourcesHelp') . '</td></tr></table>';

print dol_get_fiche_end();
llxFooter();
$db->close();
