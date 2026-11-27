<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * Integration tests of emBelcotax against a real Dolibarr database.
 *
 * Usage (inside the web container, module enabled):
 *   php custom/embelcotax/tests/Integration/run_integration.php --rollback [--year=2026]
 *
 * --dump-dir=/path copies the produced Belcotax files there before cleaning up
 * (for an external check of the files).
 * --rollback runs everything in one transaction rolled back at the end: the
 * database is left as it was. Without it, the script refuses to run.
 * Triggers of other custom modules are switched off in memory for this
 * process (no accounting/e-invoicing connector is called), and the files
 * written in the documents directory are removed at the end.
 *
 * Fixtures: third parties "TEST-BCT …", supplier invoices of the tested year
 * and of the year before, payments, a product category mapped to rubric c.
 * Exit code 0 when every check passes.
 */

if (php_sapi_name() !== 'cli') {
	exit(1);
}
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
$_SERVER['REQUEST_URI'] = '';
define('NOSESSION', 1);
define('NOREQUIREMENU', 1);
define('NOLOGIN', 1);
$htdocs = getenv('DOL_HTDOCS') ?: '/var/www/html';
require $htdocs . '/master.inc.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT . '/categories/class/categorie.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/paiementfourn.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/class/discount.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
dol_include_once('/embelcotax/class/embelcotaxdeclaration.class.php');
dol_include_once('/embelcotax/class/embelcotaxexport.class.php');

$rollback = in_array('--rollback', $argv, true);
if (!$rollback) {
	echo "Refusing to run without --rollback (the database must be left unchanged).\n";
	exit(2);
}
$year = 2026;
foreach ($argv as $a) {
	if (preg_match('/^--year=(\d{4})$/', $a, $m)) {
		$year = (int) $m[1];
	}
}
$user = new User($db);
$res = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1");
$user->fetch((int) $db->fetch_object($res)->rowid);
$user->loadRights();
$langs->setDefaultLang('fr_BE');
$langs->loadLangs(array('main', 'bills', 'embelcotax@embelcotax'));
$mysoc->setMysoc($conf);

if (!isModEnabled('embelcotax')) {
	echo "Module embelcotax is not enabled\n";
	exit(2);
}

// Only core triggers in this process: no connector of another module is called.
$kept = array();
foreach ((array) $conf->modules_parts['triggers'] as $mod => $path) {
	if (strpos((string) $path, '/custom/') === false && strpos((string) $path, '/embelcotax/') === false) {
		$kept[$mod] = $path;
	}
}
$conf->modules_parts['triggers'] = $kept;

// ---------------------------------------------------------------------------
$GLOBALS['nbok'] = 0;
$GLOBALS['fails'] = array();
$GLOBALS['section'] = '';
function section($t)
{
	$GLOBALS['section'] = $t;
	echo "\n== " . $t . "\n";
}
function check($name, $cond, $detail = '')
{
	if ($cond) {
		$GLOBALS['nbok']++;
		echo "  ok   " . $name . "\n";
	} else {
		$GLOBALS['fails'][] = $GLOBALS['section'] . ' / ' . $name . ($detail !== '' ? ' — ' . $detail : '');
		echo "  FAIL " . $name . ($detail !== '' ? ' — ' . $detail : '') . "\n";
	}
}
function approx($a, $b, $eps = 0.005)
{
	return abs((float) $a - (float) $b) <= $eps;
}
function fail($msg)
{
	global $db;
	echo "FATAL: " . $msg . "\n";
	$db->rollback();
	exit(1);
}

/**
 * Supplier third party.
 */
function makeSupplier($name, $country, $vat = '', $private = false)
{
	global $db, $user;
	$s = new Societe($db);
	$s->name = $name;
	$s->fournisseur = 1;
	$s->code_fournisseur = 'auto';
	$s->client = 0;
	$s->country_id = (int) getCountry($country, '3');
	$s->address = 'Rue de Test 1';
	$s->zip = '1000';
	$s->town = 'Bruxelles';
	$s->tva_intra = $vat;
	$s->tva_assuj = $vat !== '' ? 1 : 0;
	if ($private) {
		$s->typent_id = (int) dol_getIdFromCode($db, 'TE_PRIVATE', 'c_typent', 'code', 'id');
	}
	$id = $s->create($user);
	if ($id <= 0) {
		fail('supplier ' . $name . ': ' . $s->error . ' ' . implode(',', (array) $s->errors));
	}
	return $id;
}

/**
 * Validated supplier invoice; lines = [[desc, ht, vat, fk_product, ventilation, fk_remise_except]].
 */
function makeInvoice($socid, $date, array $lines, $type = FactureFournisseur::TYPE_STANDARD, $sourceId = 0)
{
	global $db, $user;
	static $n = 0;
	$n++;
	$f = new FactureFournisseur($db);
	$f->socid = $socid;
	$f->ref_supplier = 'TEST-BCT-' . getmypid() . '-' . $n;
	$f->date = $date;
	$f->type = $type;
	if ($sourceId) {
		$f->fk_facture_source = $sourceId;
	}
	$f->cond_reglement_id = 1;
	$id = $f->create($user);
	if ($id <= 0) {
		fail('invoice: ' . $f->error . ' ' . implode(',', (array) $f->errors));
	}
	foreach ($lines as $l) {
		$r = $f->addline($l[0], $l[1], $l[2], 0, 0, 1, $l[3] ?? 0, 0, 0, 0, $l[4] ?? 0, 0, 'HT', 1, -1, 1, array(), null, 0, 0, '', 0, 0, $l[5] ?? 0);
		if ($r <= 0) {
			fail('addline: ' . $f->error);
		}
	}
	$f->fetch($id);
	if ($f->validate($user, '', 0, 1) <= 0) {
		fail('validate: ' . $f->error . ' ' . implode(',', (array) $f->errors));
	}
	$f->fetch($id);
	return $f;
}

function pay($invoice, $date, $amount)
{
	global $db, $user;
	$p = new PaiementFourn($db);
	$p->datepaye = $date;
	$p->amounts = array($invoice->id => $amount);
	$p->multicurrency_amounts = array($invoice->id => $amount);
	$p->multicurrency_code = array($invoice->id => $invoice->multicurrency_code ?: "EUR");
	$p->multicurrency_tx = array($invoice->id => $invoice->multicurrency_tx ?: 1);
	$p->paiementid = (int) dol_getIdFromCode($db, 'VIR', 'c_paiement', 'code', 'id', 1);
	$p->num_payment = 'TEST-BCT';
	if ($p->create($user, 0) <= 0) {
		fail('payment: ' . $p->error);
	}
}

$db->begin();
$filesToRemove = array();
try {
	section('Fixtures');
	// Debtor and contact of the module.
	foreach (array(
		'EMBELCOTAX_DEBTOR_KIND' => 'organisation', 'EMBELCOTAX_DEBTOR_NAME' => 'TEST-BCT Débiteur SRL', 'EMBELCOTAX_DEBTOR_CBE' => '0308357159',
		'EMBELCOTAX_DEBTOR_STREET' => 'Boulevard du Roi Albert II', 'EMBELCOTAX_DEBTOR_NUMBER' => '33', 'EMBELCOTAX_DEBTOR_ZIP' => '1030', 'EMBELCOTAX_DEBTOR_TOWN' => 'Schaerbeek', 'EMBELCOTAX_DEBTOR_COUNTRY' => 'BE',
		'EMBELCOTAX_CONTACT_FIRSTNAME' => 'Anne', 'EMBELCOTAX_CONTACT_LASTNAME' => 'Test', 'EMBELCOTAX_CONTACT_EMAIL' => 'anne.test@example.com', 'EMBELCOTAX_CONTACT_LANG' => 'fr', 'EMBELCOTAX_CONTACT_PHONE' => '02 456 78 90',
		'EMBELCOTAX_KEY_PREFIX' => 'TEST-BCT-' . getmypid(), 'EMBELCOTAX_ONLY_MAPPED' => '0', 'EMBELCOTAX_THRESHOLD' => '250', 'EMBELCOTAX_MARK_REPLACEMENT' => '0',
	) as $k => $v) {
		dolibarr_set_const($db, $k, $v, 'chaine', 0, '', $conf->entity);
	}
	$conf->global->EMBELCOTAX_FICHE_SCHEMA = 'urn:f:d:{YEAR}:50:2';
	// No beneficiary of the real data in this test: only TEST-BCT third parties are subject.
	$db->query("UPDATE " . MAIN_DB_PREFIX . "embelcotax_beneficiary SET subject = 'no' WHERE entity = " . (int) $conf->entity);
	$db->query("DELETE FROM " . MAIN_DB_PREFIX . "embelcotax_declaration WHERE entity = " . (int) $conf->entity . " AND year = " . $year);

	$acc61320 = (int) dol_getIdFromCode($db, '61320', 'accounting_account', 'account_number', 'rowid');
	check('account 61320 exists in the chart', $acc61320 > 0);

	$cat = new Categorie($db);
	$cat->label = 'TEST-BCT avantages ' . getmypid();
	$cat->type = Categorie::TYPE_PRODUCT;
	$catId = $cat->create($user);
	check('category created', $catId > 0);
	$db->query("INSERT INTO " . MAIN_DB_PREFIX . "embelcotax_rule (entity, rule_type, rule_value, rubric) VALUES (" . (int) $conf->entity . ", 'category', '" . (int) $catId . "', 'c')");

	$prod = new Product($db);
	$prod->ref = 'TEST-BCT-GIFT-' . getmypid();
	$prod->label = 'TEST-BCT gift';
	$prod->type = Product::TYPE_PRODUCT;
	$prodId = $prod->create($user);
	check('product created', $prodId > 0);
	$cat->add_type($prod, Categorie::TYPE_PRODUCT);

	$d = function ($m, $day, $y = null) use ($year) {
		return dol_mktime(12, 0, 0, $m, $day, $y ?: $year);
	};

	// 1. Lawyer, natural person, VAT exempt: fees (default rubric b).
	$sLawyer = makeSupplier('TEST-BCT Avocat Dewit', 'BE', '', true);
	$invPrev = makeInvoice($sLawyer, $d(11, 15, $year - 1), array(array('Honoraires ' . ($year - 1), 300, 0)));
	$inv1 = makeInvoice($sLawyer, $d(3, 10), array(array('Honoraires mars', 1000, 0)));
	$cn1 = makeInvoice($sLawyer, $d(4, 2), array(array('Note de crédit', -200, 0)), FactureFournisseur::TYPE_CREDIT_NOTE, $inv1->id);
	pay($inv1, $d(5, 1), 500);
	pay($invPrev, $d(1, 20), 300);

	// 2. Belgian company, commissions on account 61320 + an unmapped line (default rubric a).
	$sAgent = makeSupplier('TEST-BCT Agent SRL', 'BE', 'BE0503832450');
	$inv2 = makeInvoice($sAgent, $d(6, 30), array(array('Commission', 2000, 21, 0, $acc61320), array('Frais divers', 100, 21)));
	pay($inv2, $d(7, 15), (float) $inv2->total_ttc);

	// 3. Self-employed with a gift (product in the category mapped to c, VAT included) + fees.
	$sCoach = makeSupplier('TEST-BCT Coach indépendant', 'BE', '', true);
	$inv3 = makeInvoice($sCoach, $d(9, 1), array(array('Cadeau', 300, 21, $prodId), array('Coaching', 900, 0)));

	// 4. Foreign company outside the EEA (rubric a), credit note turned into a discount and used.
	$sUk = makeSupplier('TEST-BCT UK Ltd', 'GB', 'GB123456789');
	$inv4 = makeInvoice($sUk, $d(2, 1), array(array('Consulting', 1500, 0)));
	$cn4 = makeInvoice($sUk, $d(2, 10), array(array('Credit', -100, 0)), FactureFournisseur::TYPE_CREDIT_NOTE, $inv4->id);
	$disc = new DiscountAbsolute($db);
	$disc->fk_soc = $sUk;
	$disc->socid = $sUk;
	$disc->discount_type = 1;
	$disc->amount_ht = $disc->multicurrency_amount_ht = 100;
	$disc->amount_tva = $disc->multicurrency_amount_tva = 0;
	$disc->amount_ttc = $disc->multicurrency_amount_ttc = 100;
	$disc->tva_tx = 0;
	$disc->fk_invoice_supplier_source = $cn4->id;
	$disc->description = '(CREDIT_NOTE)';
	$discId = $disc->create($user);
	check('discount from credit note created', $discId > 0, $disc->error);
	$inv4b = makeInvoice($sUk, $d(3, 1), array(array('Consulting 2', 500, 0), array('(CREDIT_NOTE)', -100, 0, 0, 0, $discId)));
	pay($inv4b, $d(3, 20), 400);

	// 5. Below the threshold.
	$sSmall = makeSupplier('TEST-BCT Petit', 'BE', '', true);
	makeInvoice($sSmall, $d(10, 1), array(array('Petite prestation', 200, 0)));

	// 5b. Subject supplier without default rubric (E2E finding A1).
	$sNoRubric = makeSupplier('TEST-BCT Sans rubrique', 'BE', '', true);
	makeInvoice($sNoRubric, $d(10, 5), array(array('Traductions', 640, 0)));

	// 6. Regular supplier with VAT, not subject.
	$sRegular = makeSupplier('TEST-BCT Fournisseur TVA', 'FR', 'FR83813952082');
	makeInvoice($sRegular, $d(8, 1), array(array('Licence', 5000, 20)));

	section('Beneficiaries');
	$setB = function ($socid, array $fields) use ($db, $user) {
		$b = new EmbelcotaxBeneficiary($db);
		$b->fetchBySoc($socid);
		foreach ($fields as $k => $v) {
			$b->$k = $v;
		}
		return $b->save($user);
	};
	check('lawyer saved', $setB($sLawyer, array('subject' => 'yes', 'rubric' => 'b', 'ssin' => '99090999997', 'firstname' => 'Jean', 'lastname' => 'Dewit', 'profession' => 'Avocat')) > 0);
	check('agent saved', $setB($sAgent, array('subject' => 'yes', 'rubric' => 'a')) > 0);
	check('coach saved', $setB($sCoach, array('subject' => 'yes', 'rubric' => 'b', 'firstname' => 'Marie', 'lastname' => 'Coach', 'profession' => 'Coach', 'nature_c' => 'Cadeau de fin d\'année')) > 0);
	check('uk saved', $setB($sUk, array('subject' => 'yes', 'rubric' => 'a')) > 0);
	check('no-rubric saved', $setB($sNoRubric, array('subject' => 'yes', 'rubric' => '', 'ssin' => '00000000128')) > 0);
	check('small saved', $setB($sSmall, array('subject' => 'yes', 'rubric' => 'b', 'ssin' => '00000000128')) > 0);

	$repo = new EmbelcotaxRepository($db, $conf->entity);
	$cands = $repo->getCandidates($year);
	check('candidates list the regular supplier', isset($cands[$sRegular]));
	check('UK supplier signalled outside EEA', isset($cands[$sUk]) && in_array('OutsideEea', $cands[$sUk]['signals'], true));
	check('lawyer signalled (no VAT number, no VAT)', isset($cands[$sLawyer]) && in_array('NoVatNumber', $cands[$sLawyer]['signals'], true) && in_array('NoVatCharged', $cands[$sLawyer]['signals'], true));
	check('agent: mapped amount 2000', isset($cands[$sAgent]) && approx($cands[$sAgent]['mapped_ht'], 2000));
	check('regular FR supplier has no signal', isset($cands[$sRegular]) && empty($cands[$sRegular]['signals']), json_encode($cands[$sRegular]['signals'] ?? null));

	section('Computation');
	$decl = new EmbelcotaxDeclaration($db);
	check('declaration created', $decl->create($user, $year) > 0, $decl->error);
	$dbgB = $repo->getSubjectBeneficiaries();
	$dbgD = $repo->loadYearData($year, array_keys($dbgB));
	echo "  [info] beneficiaries=" . count($dbgB) . " lines=" . count($dbgD['lines']) . " payments=" . count($dbgD['payments']) . " err=" . $db->lasterror() . "\n";
	$n = $decl->compute($user);
	echo "  [info] compute=" . $n . " err=" . $decl->error . "\n";
	check('4 forms to declare', $n === 4, (string) $n);
	$bySoc = array();
	foreach ($decl->getFiches() as $f) {
		$bySoc[(int) $f['fk_soc']] = $f;
	}
	$fl = $bySoc[$sLawyer];
	check('lawyer: fees = 1000 - 200', approx($fl['amounts']['b'], 800), (string) $fl['amounts']['b']);
	check('lawyer: paid = 500 (invoice of the year) + 300 (previous year)', approx($fl['amount_paid'], 800), (string) $fl['amount_paid']);
	check('lawyer: included', (int) $fl['included'] === 1);
	$fa = $bySoc[$sAgent];
	check('agent: commissions 2000 + 100', approx($fa['amounts']['a'], 2100), (string) $fa['amounts']['a']);
	check('agent: paid 2100 excl. VAT', approx($fa['amount_paid'], 2100), (string) $fa['amount_paid']);
	$fc = $bySoc[$sCoach];
	check('coach: benefit VAT included 363', approx($fc['amounts']['c'], 363), (string) $fc['amounts']['c']);
	check('coach: fees 900', approx($fc['amounts']['b'], 900));
	check('coach: nothing paid', approx($fc['amount_paid'], 0));
	$fu = $bySoc[$sUk];
	check('UK: 1500 - 100 (credit note) + 500 - discount line not counted twice = 1900', approx($fu['amounts']['a'], 1900), (string) $fu['amounts']['a']);
	check('UK: paid = 400 actually paid on the invoice consuming the credit note discount (not 500)', approx($fu['amount_paid'], 400), (string) $fu['amount_paid']);
	$fs = $bySoc[$sSmall];
	check('small: below threshold, not included', (int) $fs['included'] === 0 && approx($fs['total'], 200));
	check('regular supplier has no form', !isset($bySoc[$sRegular]));
	$fn = $bySoc[$sNoRubric] ?? null;
	check('supplier without rubric: form kept with blocking anomaly', $fn !== null && (int) $fn['included'] === 0 && in_array('LinesWithoutRubric', $fn['alerts'], true));
	$codes = array_map(function ($p) {
		return $p['code'];
	}, $decl->blockingProblems());
	check('validation blocked while lines have no rubric', in_array('LinesWithoutRubric', $codes, true));
	$setB($sNoRubric, array('subject' => 'no'));
	$decl->compute($user);
	check('UK: organisation without BCE but with address: no blocking anomaly', !EmbelcotaxChecker::hasBlocking($fu['anomalies']), json_encode($fu['anomalies']));
	check('agent: BCE derived from VAT number', $decl->beneficiaryData($fa)['cbe'] === '0503832450');

	section('Adjustment');
	$r = $decl->adjustFiche($user, (int) $fc['rowid'], array('b' => 950), '');
	check('adjustment without reason refused', $r === -2);
	$r = $decl->adjustFiche($user, (int) $fc['rowid'], array('b' => 950, 'comment' => 'Note TEST-BCT'), 'Facture complémentaire hors Dolibarr');
	check('adjustment saved', $r === 1, $decl->error);
	$fc = $decl->getFiche((int) $fc['rowid']);
	check('adjusted amount kept and flagged manual', approx($fc['amounts']['b'], 950) && (int) $fc['manual'] === 1);
	$decl->compute($user);
	$fc = $decl->getFiche((int) $fc['rowid']);
	check('recompute keeps the manual amount', approx($fc['amounts']['b'], 950) && approx($fc['computed_b'], 900));
	$logs = $decl->getLogs((int) $fc['rowid']);
	check('adjustment traced in the log', !empty($logs) && $logs[0]->action === 'adjust' && strpos($logs[0]->message, '900') !== false);
	$decl->adjustFiche($user, (int) $fs['rowid'], array('include_mode' => 'force'), '');
	check('forced form below threshold is included', (int) $decl->getFiche((int) $fs['rowid'])['included'] === 1);
	$decl->adjustFiche($user, (int) $fs['rowid'], array('include_mode' => 'auto'), '');
	// A third party no longer subject leaves the file, even with manual amounts.
	$setB($sCoach, array('subject' => 'no'));
	$decl->compute($user);
	$tmp = $decl->getFiche((int) $fc['rowid']);
	check('no longer subject: excluded despite manual amounts', (int) $tmp['included'] === 0 && in_array('NotSubjectAnymore', $tmp['alerts'], true));
	$setB($sCoach, array('subject' => 'yes'));
	$decl->compute($user);
	check('subject again: included with its manual amounts', (int) $decl->getFiche((int) $fc['rowid'])['included'] === 1 && approx($decl->getFiche((int) $fc['rowid'])['amounts']['b'], 950));

	section('Validation and file');
	$save = getDolGlobalString('EMBELCOTAX_CONTACT_EMAIL');
	$conf->global->EMBELCOTAX_CONTACT_EMAIL = 'not-an-email';
	$r = $decl->validate($user);
	check('validation refused with blocking anomaly (contact e-mail)', $r === -2 && in_array('ContactEmailMissing', $decl->errors, true), implode('|', $decl->errors));
	$conf->global->EMBELCOTAX_CONTACT_EMAIL = $save;
	$r = $decl->validate($user);
	check('validation OK', $r === 1, $decl->error . ' ' . implode(' | ', $decl->errors));
	$file = embelcotaxOutputDir() . '/' . $year . '/' . $decl->file_name;
	$moduleDir = !empty($conf->embelcotax->dir_output) ? $conf->embelcotax->dir_output : DOL_DATA_ROOT . '/embelcotax';
	check('file stored outside the module output directory served by document.php', strpos($file, rtrim($moduleDir, '/') . '/') !== 0, $file);
	require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
	$reader = new User($db);
	$reader->rights = new stdClass();
	$reader->rights->embelcotax = new stdClass();
	$reader->rights->embelcotax->read = 1;
	$acc = dol_check_secure_access_document('embelcotax', $year . '/' . $decl->file_name, $conf->entity, $reader);
	check('document.php gives no access to the file with the read permission', empty($acc['accessallowed']) || !is_file((string) $acc['original_file']), json_encode($acc));
	$filesToRemove[] = $file;
	check('file written', is_file($file));
	$content = (string) @file_get_contents($file);
	check('sha256 stored', hash('sha256', $content) === $decl->file_hash);
	$validator = new EmbelcotaxSchemaValidator(dol_buildpath('/embelcotax/schemas/' . $year, 0));
	check('file valid against the official schemas', $validator->validateFile($content) === array(), json_encode($validator->validateFile($content)));
	$docs = array_values(EmbelcotaxJsonl::decode($content));
	check('2 resources + 4 beneficiaries + 4 forms', count($docs) === 10, (string) count($docs));
	$fiches = array_values(array_filter($docs, function ($x) {
		return strpos($x['$s'], 'urn:f:d:') === 0;
	}));
	$byB = array();
	foreach ($fiches as $x) {
		$byB[$x['b']] = $x;
	}
	$jl = new EmbelcotaxJsonl('TEST-BCT-' . getmypid(), $year);
	$lf = $byB[$jl->beneficiaryKey($sLawyer)] ?? array();
	check('lawyer form: 2061 = 800, no 2065 (paid = total)', ($lf['2061'] ?? null) === 800.0 && !isset($lf['2065']), json_encode($lf));
	check('lawyer form: profession', ($lf['2107'] ?? '') === 'Avocat');
	$cf = $byB[$jl->beneficiaryKey($sCoach)] ?? array();
	check('coach form: 2062 363, nature, 2061 950, nil (2031=1, 2065=0)', ($cf['2062'] ?? null) === 363.0 && ($cf['2103'] ?? '') !== '' && ($cf['2061'] ?? null) === 950.0 && ($cf['2031'] ?? '') === '1' && ($cf['2065'] ?? null) === 0.0, json_encode($cf));
	check('no 2064 sent', strpos($content, '"2064"') === false);
	$res = array_values(array_filter($docs, function ($x) use ($jl, $sLawyer) {
		return $x['k'] === $jl->beneficiaryKey($sLawyer);
	}));
	check('lawyer resource: person with national number', isset($res[0]) && $res[0]['$s'] === 'urn:r:d:p:1' && $res[0]['i']['ssin'] === '99090999997' && $res[0]['a']['l'] === '150');
	$ukRes = array_values(array_filter($docs, function ($x) use ($jl, $sUk) {
		return $x['k'] === $jl->beneficiaryKey($sUk);
	}));
	check('UK resource: VAT number and country code 112', isset($ukRes[0]) && $ukRes[0]['i']['vat'] === 'GB123456789' && $ukRes[0]['a']['l'] === '112');
	check('status validated', $decl->status === 1);
	check('adjust refused once validated', $decl->adjustFiche($user, (int) $fc['rowid'], array('b' => 1), 'x') < 0);

	section('Snapshot');
	$setB($sLawyer, array('profession' => 'Notaire'));
	$decl2 = new EmbelcotaxDeclaration($db);
	$decl2->fetch($decl->id);
	$snap = $decl2->beneficiaryData($decl2->getFiche((int) $fl['rowid']));
	check('validated declaration uses the frozen snapshot', $snap['profession'] === 'Avocat');
	$setB($sLawyer, array('profession' => 'Avocat'));

	section('Exports');
	$exp = new EmbelcotaxExport($decl2, false);
	$csv = $exp->csv();
	check('CSV has a header and 6 forms (one kept for history, not subject anymore)', substr_count($csv, "\r\n") === 7, (string) substr_count($csv, "\r\n"));
	check('CSV masks the national number without the right', strpos($csv, '99.09.09-999.97') === false && strpos($csv, '•') !== false);
	$pdf = $exp->pdf('summary');
	check('PDF summary generated', strpos($pdf, '%PDF') === 0 && strlen($pdf) > 1000);
	$pdf = $exp->pdf('forms');
	check('PDF forms generated', strpos($pdf, '%PDF') === 0 && strlen($pdf) > 1000);

	section('Sending and correction');
	check('marked as sent', $decl2->markSent($user, 'BOW-TEST-1', $d(2, 15, $year + 1)) === 1);
	check('reopened', $decl2->reopen($user) === 1);
	$decl2->adjustFiche($user, (int) $fa['rowid'], array('a' => 2200), 'Commission oubliée');
	$decl2->adjustFiche($user, (int) $fu['rowid'], array('include_mode' => 'exclude'), '');
	$r = $decl2->validate($user);
	check('second validation OK', $r === 1, $decl2->error . ' ' . implode(' | ', $decl2->errors));
	$filesToRemove[] = embelcotaxOutputDir() . '/' . $year . '/' . $decl2->file_name;
	$filesToRemove[] = embelcotaxOutputDir() . '/' . $year . '/' . $decl2->file_corrective;
	check('corrective file produced', $decl2->file_corrective !== '' && is_file(embelcotaxOutputDir() . '/' . $year . '/' . $decl2->file_corrective));
	$corr = (string) @file_get_contents(embelcotaxOutputDir() . '/' . $year . '/' . $decl2->file_corrective);
	check('corrective file valid against the schemas', $validator->validateFile($corr) === array(), json_encode($validator->validateFile($corr)));
	$cdocs = array_values(EmbelcotaxJsonl::decode($corr));
	$cf = array_values(array_filter($cdocs, function ($x) {
		return strpos($x['$s'], 'urn:f:d:') === 0;
	}));
	$del = array_values(array_filter($cdocs, function ($x) {
		return $x['$s'] === 'urn:f:x:1';
	}));
	check('corrective: only the changed form (agent)', count($cf) === 1 && $cf[0]['b'] === $jl->beneficiaryKey($sAgent) && $cf[0]['2060'] === 2200.0, json_encode($cf));
	check('corrective: same key as the first sending', count($cf) === 1 && $cf[0]['k'] === $fa['fiche_key']);
	check('corrective: deletion of the excluded UK form', count($del) === 1 && $del[0]['k'] === $fu['fiche_key']);
	$full = (string) @file_get_contents(embelcotaxOutputDir() . '/' . $year . '/' . $decl2->file_name);
	check('full file also deletes the excluded form', strpos($full, '"urn:f:x:1"') !== false && $validator->validateFile($full) === array());
	check('second sending', $decl2->markSent($user, 'BOW-TEST-2', dol_now()) === 1 && $decl2->nb_sent === 2);
	check('delete refused after sending', $decl2->delete($user) < 0);
} catch (Throwable $e) {
	check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

$db->rollback();
$dumpDir = '';
foreach ($argv as $a) {
	if (strpos($a, '--dump-dir=') === 0) {
		$dumpDir = substr($a, 11);
	}
}
foreach ($filesToRemove as $f) {
	if ($dumpDir !== '' && $f !== '' && is_file($f)) {
		@copy($f, rtrim($dumpDir, '/') . '/' . basename($f));
	}
	if ($f !== '' && is_file($f)) {
		@unlink($f);
	}
}
echo "\n" . $GLOBALS['nbok'] . " checks OK, " . count($GLOBALS['fails']) . " failed (database rolled back)\n";
foreach ($GLOBALS['fails'] as $f) {
	echo " - " . $f . "\n";
}
exit(empty($GLOBALS['fails']) ? 0 : 1);
