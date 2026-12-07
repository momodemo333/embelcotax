<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    index.php
 * \ingroup embelcotax
 * \brief   Yearly 281.50 declaration: forms per beneficiary, computation,
 *          validation, Belcotax file, sending, correction.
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

require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';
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
// null = every third party; otherwise only those the user is sales representative of.
$allowedSocids = embelcotaxAllowedSocids($db, $user);
$canWrite = $user->hasRight('embelcotax', 'write');
$canDeclare = $user->hasRight('embelcotax', 'declare');

$action = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');
$nowYear = (int) dol_print_date(dol_now(), '%Y');
$defaultYear = ((int) dol_print_date(dol_now(), '%m') <= 6) ? $nowYear - 1 : $nowYear;
$year = GETPOSTINT('year') ?: $defaultYear;
if ($year < 2000 || $year > $nowYear + 1) {
	$year = $defaultYear;
}

$decl = new EmbelcotaxDeclaration($db);
$found = $decl->fetch(0, $year);
$self = $_SERVER['PHP_SELF'] . '?year=' . $year;

/*
 * Actions (every action that changes data checks the anti-CSRF token)
 */
if (in_array($action, array('create', 'compute', 'confirm_validate', 'marksent', 'confirm_reopen', 'confirm_delete'), true) && !embelcotaxCheckToken()) {
	accessforbidden($langs->trans('EBTErrorToken'));
}
if ($action === 'create' && $canWrite && $found === 0) {
	if ($decl->create($user, $year) > 0) {
		$n = $decl->compute($user);
		if ($n >= 0) {
			setEventMessages($langs->trans('EBTComputed', $n), null, 'mesgs');
		} else {
			setEventMessages($langs->trans($decl->error), array_map('dol_escape_htmltag', $decl->errors), 'errors');
		}
	} else {
		setEventMessages($langs->trans('Error') . ' ' . $decl->error, null, 'errors');
	}
	header('Location: ' . $self);
	exit;
}
if ($found > 0) {
	if ($action === 'compute' && $canWrite) {
		$n = $decl->compute($user);
		if ($n >= 0) {
			setEventMessages($langs->trans('EBTComputed', $n), null, 'mesgs');
		} else {
			setEventMessages($langs->trans($decl->error), array_map('dol_escape_htmltag', $decl->errors), 'errors');
		}
		header('Location: ' . $self);
		exit;
	}
	if ($action === 'confirm_validate' && $confirm === 'yes' && $canDeclare) {
		$r = $decl->validate($user);
		if ($r > 0) {
			setEventMessages($langs->trans('EBTValidated'), null, 'mesgs');
		} else {
			$msgs = array();
			foreach ($decl->errors as $e) {
				$e = preg_replace_callback('/\b([A-Z][A-Za-z]+)$/', function ($m) use ($langs) {
					return $langs->transnoentitiesnoconv('EBTAnomaly_' . $m[1]) !== 'EBTAnomaly_' . $m[1] ? $langs->transnoentitiesnoconv('EBTAnomaly_' . $m[1]) : $m[1];
				}, $e);
				// Messages hold third party names: escaped, they are shown as HTML.
				$msgs[] = dol_escape_htmltag($e);
			}
			setEventMessages($langs->trans($decl->error), $msgs, 'errors');
		}
		header('Location: ' . $self);
		exit;
	}
	if ($action === 'marksent' && $canDeclare) {
		$ref = GETPOST('sent_ref', 'alphanohtml');
		$date = dol_mktime(12, 0, 0, GETPOSTINT('sent_datemonth'), GETPOSTINT('sent_dateday'), GETPOSTINT('sent_dateyear'));
		if ($decl->markSent($user, $ref, $date ?: dol_now()) > 0) {
			setEventMessages($langs->trans('EBTMarkedSent'), null, 'mesgs');
		} else {
			setEventMessages($langs->trans($decl->error ?: 'Error'), null, 'errors');
		}
		header('Location: ' . $self);
		exit;
	}
	if ($action === 'confirm_reopen' && $confirm === 'yes' && $canDeclare) {
		$decl->reopen($user);
		header('Location: ' . $self);
		exit;
	}
	if ($action === 'confirm_delete' && $confirm === 'yes' && $canDeclare) {
		if ($decl->delete($user) > 0) {
			setEventMessages($langs->trans('RecordDeleted'), null, 'mesgs');
		} else {
			setEventMessages($langs->trans($decl->error ?: 'Error'), null, 'errors');
		}
		header('Location: ' . $self);
		exit;
	}
}

/*
 * View
 */
$form = new Form($db);
llxHeader('', $langs->trans('BelcotaxMenu') . ' ' . $year, '', '', 0, 0, '', '', '', 'mod-embelcotax page-index');

print load_fiche_titre($langs->trans('EBTDeclarationTitle', $year), '', 'fa-file-invoice-dollar');

// Year selector and other declarations.
print '<form method="GET" action="' . $_SERVER['PHP_SELF'] . '" class="inline-block marginbottomonly">';
print $langs->trans('EBTIncomeYear') . ' <select name="year" class="flat" onchange="this.form.submit()">';
for ($y = $nowYear + 1; $y >= $nowYear - 4; $y--) {
	print '<option value="' . $y . '"' . ($y === $year ? ' selected' : '') . '>' . $y . '</option>';
}
print '</select> <noscript><input type="submit" class="button small" value="' . $langs->trans('Refresh') . '"></noscript></form>';
$others = EmbelcotaxDeclaration::listAll($db);
if (count($others) > 1 || (count($others) === 1 && (int) $others[0]->year !== $year)) {
	print ' &nbsp; <span class="opacitymedium">' . $langs->trans('EBTOtherYears') . ':</span> ';
	foreach ($others as $o) {
		if ((int) $o->year !== $year) {
			print '<a href="' . $_SERVER['PHP_SELF'] . '?year=' . (int) $o->year . '">' . (int) $o->year . '</a> ' . embelcotaxStatusBadge((int) $o->status) . ' &nbsp; ';
		}
	}
}

print '<div class="info">' . $langs->trans('EBTDisclaimer') . '</div>';

if ($found === 0) {
	print '<div class="opacitymedium margintoponly">' . $langs->trans('EBTNoDeclarationYet', $year) . '</div>';
	if ($canWrite) {
		print '<div class="tabsAction"><a class="butAction" href="' . $self . '&action=create&token=' . newToken() . '">' . $langs->trans('EBTCreateDeclaration', $year) . '</a></div>';
	}
	print '<div class="opacitymedium">' . $langs->trans('EBTHowItWorks') . '</div>';
	llxFooter();
	$db->close();
	exit;
}

// Confirmations.
if ($action === 'validate') {
	print $form->formconfirm($self, $langs->trans('EBTValidate'), $langs->trans('EBTConfirmValidate', $year), 'confirm_validate', '', 0, 1);
}
if ($action === 'reopen') {
	print $form->formconfirm($self, $langs->trans('EBTReopen'), $langs->trans('EBTConfirmReopen'), 'confirm_reopen', '', 0, 1);
}
if ($action === 'delete') {
	print $form->formconfirm($self, $langs->trans('Delete'), $langs->trans('EBTConfirmDelete', $year), 'confirm_delete', '', 0, 1);
}

$fiches = $decl->getFiches();
if ($allowedSocids !== null) {
	// Same restriction as the form and the third party tab.
	$fiches = array_filter($fiches, function ($f) use ($allowedSocids) {
		return in_array((int) $f['fk_soc'], $allowedSocids, true);
	});
	print info_admin($langs->trans('EBTLimitedToYourThirdParties'), 0, 0, 'info');
}

// Summary card.
print '<div class="fichecenter"><div class="fichehalfleft">';
print '<table class="border centpercent tableforfield">';
print '<tr><td class="titlefield">' . $langs->trans('EBTStatus') . '</td><td>' . embelcotaxStatusBadge($decl->status) . ($decl->nb_sent > 0 ? ' <span class="opacitymedium">(' . $langs->trans('EBTNbSent', $decl->nb_sent) . ')</span>' : '') . '</td></tr>';
print '<tr><td>' . $langs->trans('EBTNbFiches') . '</td><td>' . (int) $decl->nb_fiches . ' / ' . count($fiches) . '</td></tr>';
print '<tr><td>' . $langs->trans('EBTTotalDeclared') . '</td><td class="amount">' . price($decl->total, 0, $langs, 1, -1, 2, $conf->currency) . '</td></tr>';
print '<tr><td>' . $langs->trans('EBTLastCompute') . '</td><td>' . dol_print_date($decl->date_compute, 'dayhour') . '</td></tr>';
if ($decl->status >= 1) {
	print '<tr><td>' . $langs->trans('EBTValidatedOn') . '</td><td>' . dol_print_date($decl->date_valid, 'dayhour') . '</td></tr>';
}
if ($decl->status >= 2 || $decl->sent_ref !== '') {
	print '<tr><td>' . $langs->trans('EBTSentRef') . '</td><td>' . dol_escape_htmltag($decl->sent_ref) . ' — ' . dol_print_date($decl->date_sent, 'day') . '</td></tr>';
}
print '</table></div><div class="fichehalfright">';

// Files.
if ($decl->status >= 1 && $decl->file_name !== '' && !embelcotaxCanGetFiles($user)) {
	print '<span class="opacitymedium">' . $langs->trans('EBTFilesNeedRights') . '</span>';
} elseif ($decl->status >= 1 && $decl->file_name !== '') {
	$dl = dol_buildpath('/embelcotax/download.php', 1) . '?id=' . $decl->id . '&type=';
	print '<table class="border centpercent tableforfield">';
	print '<tr><td class="titlefield">' . $langs->trans('EBTFile') . '</td><td><a href="' . $dl . 'jsonl">' . img_picto('', 'download', 'class="pictofixedwidth"') . dol_escape_htmltag($decl->file_name) . '</a><br><span class="opacitymedium small">SHA-256 ' . dol_escape_htmltag($decl->file_hash) . '</span></td></tr>';
	if ($decl->file_corrective !== '') {
		print '<tr><td>' . $langs->trans('EBTCorrectiveFile') . '</td><td><a href="' . $dl . 'correction">' . img_picto('', 'download', 'class="pictofixedwidth"') . dol_escape_htmltag($decl->file_corrective) . '</a><br><span class="opacitymedium small">' . $langs->trans('EBTCorrectiveHelp') . '</span></td></tr>';
	}
	print '</table>';
}
print '<div class="margintoponly">';
$dl = dol_buildpath('/embelcotax/download.php', 1) . '?id=' . $decl->id . '&type=';
print '<a class="butAction small" href="' . $dl . 'csv">' . img_picto('', 'download', 'class="pictofixedwidth"') . 'CSV</a>';
print '<a class="butAction small" href="' . $dl . 'pdfsummary">' . img_picto('', 'pdf', 'class="pictofixedwidth"') . $langs->trans('EBTPdfSummary') . '</a>';
print '<a class="butAction small" href="' . $dl . 'pdfforms">' . img_picto('', 'pdf', 'class="pictofixedwidth"') . $langs->trans('EBTPdfForms') . '</a>';
print '</div>';
print '</div></div><div class="clearboth"></div>';

// Blocking problems (debtor, contact, forms).
$problems = $decl->status === 0 ? $decl->blockingProblems() : array();
if (!empty($problems)) {
	print '<div class="error"><b>' . $langs->trans('EBTBlockingTitle') . '</b><ul>';
	foreach ($problems as $p) {
		if ($allowedSocids !== null && isset($p['socid']) && !in_array((int) $p['socid'], $allowedSocids, true)) {
			continue;
		}
		$who = isset($p['socid']) ? '<a href="' . dol_buildpath('/embelcotax/beneficiary.php', 1) . '?socid=' . (int) $p['socid'] . '">' . dol_escape_htmltag($p['name']) . '</a>: ' : '<a href="' . dol_buildpath('/embelcotax/admin/setup.php', 1) . '">' . $langs->trans('Setup') . '</a>: ';
		print '<li>' . $who . dol_escape_htmltag($langs->trans('EBTAnomaly_' . $p['code'])) . '</li>';
	}
	print '</ul></div>';
}

// Buttons.
print '<div class="tabsAction">';
if ($decl->status === 0) {
	if ($canWrite) {
		print '<a class="butAction" href="' . $self . '&action=compute&token=' . newToken() . '">' . $langs->trans('EBTRecompute') . '</a>';
	}
	if ($canDeclare) {
		if (empty($problems) && ($decl->nb_fiches > 0 || $decl->nb_sent > 0)) {
			print '<a class="butAction" href="' . $self . '&action=validate&token=' . newToken() . '">' . $langs->trans('EBTValidate') . '</a>';
		} else {
			print '<span class="butActionRefused classfortooltip" title="' . dol_escape_htmltag($langs->trans('EBTValidateRefused')) . '">' . $langs->trans('EBTValidate') . '</span>';
		}
		if ($decl->nb_sent === 0) {
			print '<a class="butActionDelete" href="' . $self . '&action=delete&token=' . newToken() . '">' . $langs->trans('Delete') . '</a>';
		}
	}
} elseif ($canDeclare) {
	print '<a class="butAction" href="' . $self . '&action=reopen&token=' . newToken() . '">' . $langs->trans('EBTReopen') . '</a>';
}
print '</div>';

// Mark as sent.
if ($decl->status === 1 && $canDeclare) {
	print '<form method="POST" action="' . $self . '" class="margintoponly">';
	print '<input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="marksent">';
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent"><tr class="liste_titre"><td colspan="3">' . $langs->trans('EBTMarkSentTitle') . '</td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EBTSentRef') . ' <input type="text" name="sent_ref" class="minwidth200" placeholder="' . dol_escape_htmltag($langs->trans('EBTSentRefPlaceholder')) . '"></td>';
	print '<td>' . $langs->trans('Date') . ' ' . $form->selectDate(dol_now(), 'sent_date', 0, 0, 0, '', 1, 0) . '</td>';
	print '<td class="right"><input type="submit" class="button" value="' . $langs->trans('EBTMarkSent') . '"></td></tr></table></div>';
	print '<span class="opacitymedium small">' . $langs->trans('EBTMarkSentHelp') . '</span></form>';
}

// Forms.
print '<div class="div-table-responsive margintoponly">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>#</th><th>' . $langs->trans('EBTBeneficiary') . '</th>';
foreach (array('a', 'b', 'c', 'd') as $r) {
	print '<th class="right" title="' . dol_escape_htmltag($langs->trans('EBTRubric_' . $r)) . '">' . $langs->trans('EBTRubricShort_' . $r) . '</th>';
}
print '<th class="right">' . $langs->trans('EBTTotalE') . '</th><th class="right">' . $langs->trans('EBTPaidG') . '</th>';
print '<th class="center">' . $langs->trans('EBTIncluded') . '</th><th>' . $langs->trans('EBTChecks') . '</th></tr>';
if (empty($fiches)) {
	print '<tr class="oddeven"><td colspan="10"><span class="opacitymedium">' . $langs->trans('EBTNoFicheHelp') . ' <a href="' . dol_buildpath('/embelcotax/candidates.php', 1) . '?year=' . $year . '">' . $langs->trans('BelcotaxCandidates') . '</a></span></td></tr>';
}
$sum = array('a' => 0, 'b' => 0, 'c' => 0, 'd' => 0, 't' => 0, 'p' => 0);
foreach ($fiches as $f) {
	$url = dol_buildpath('/embelcotax/fiche.php', 1) . '?id=' . (int) $f['rowid'];
	print '<tr class="oddeven' . ((int) $f['included'] ? '' : ' opacitymedium') . '">';
	print '<td>' . (int) $f['seq'] . '</td>';
	print '<td><a href="' . $url . '">' . dol_escape_htmltag((string) $f['soc_name']) . '</a>' . ((int) $f['manual'] ? ' <span class="badge badge-info" title="' . dol_escape_htmltag((string) $f['adjust_note']) . '">' . $langs->trans('EBTManual') . '</span>' : '') . '</td>';
	foreach (array('a', 'b', 'c', 'd') as $r) {
		print '<td class="right nowraponall">' . ($f['amounts'][$r] > 0 ? price($f['amounts'][$r], 0, $langs, 1, -1, 2) : '') . '</td>';
	}
	print '<td class="right nowraponall"><b>' . price($f['total'], 0, $langs, 1, -1, 2) . '</b></td>';
	print '<td class="right nowraponall">' . price((float) $f['amount_paid'], 0, $langs, 1, -1, 2) . '</td>';
	$modeLabel = $f['include_mode'] === 'auto' ? '' : ' <span class="opacitymedium small">(' . $langs->trans('EBTMode_' . $f['include_mode']) . ')</span>';
	print '<td class="center">' . ((int) $f['included'] ? img_picto($langs->trans('Yes'), 'tick') : $langs->trans('EBTBelowThresholdShort')) . $modeLabel . '</td>';
	$alerts = '';
	foreach ($f['alerts'] as $al) {
		$alerts .= ' <span class="badge badge-secondary">' . dol_escape_htmltag($langs->trans('EBTAlert_' . $al)) . '</span>';
	}
	print '<td>' . embelcotaxAnomaliesHtml($f['anomalies']) . $alerts . '</td>';
	print '</tr>';
	if ((int) $f['included']) {
		foreach (array('a', 'b', 'c', 'd') as $r) {
			$sum[$r] += $f['amounts'][$r];
		}
		$sum['t'] += $f['total'];
		$sum['p'] += (float) $f['amount_paid'];
	}
}
if (!empty($fiches)) {
	print '<tr class="liste_total"><td></td><td>' . $langs->trans('EBTTotalIncluded') . '</td>';
	foreach (array('a', 'b', 'c', 'd', 't', 'p') as $r) {
		print '<td class="right nowraponall">' . price($sum[$r], 0, $langs, 1, -1, 2) . '</td>';
	}
	print '<td></td><td></td></tr>';
}
print '</table></div>';

// Audit trail.
$logs = $decl->getLogs();
if (!empty($logs)) {
	print '<br><details><summary>' . $langs->trans('EBTHistory') . ' (' . count($logs) . ')</summary>';
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Date') . '</th><th>' . $langs->trans('User') . '</th><th>' . $langs->trans('Action') . '</th><th>' . $langs->trans('Description') . '</th></tr>';
	foreach ($logs as $l) {
		print '<tr class="oddeven"><td class="nowraponall">' . dol_print_date($l->datec, 'dayhour') . '</td><td>' . dol_escape_htmltag((string) $l->login) . '</td><td>' . $langs->trans('EBTLog_' . $l->action) . '</td><td>' . dol_escape_htmltag((string) $l->message) . '</td></tr>';
	}
	print '</table></details>';
}

llxFooter();
$db->close();
