<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * Demo data for manual and browser tests of emBelcotax (screenshots).
 *
 * Usage (inside the web container, module enabled):
 *   php custom/embelcotax/tests/Integration/demo_fixtures.php create [--year=2026]
 *   php custom/embelcotax/tests/Integration/demo_fixtures.php delete
 *
 * create: fictitious suppliers "TEST-BCT …" with validated supplier invoices
 *         (forced references TEST-BCT-…: the numbering of the instance is not
 *         used), payments, and their Belcotax data. Triggers of other custom
 *         modules are switched off for this process.
 * delete: removes every TEST-BCT supplier, its invoices and payments, and the
 *         emBelcotax data of the demo (declarations of the demo year included).
 * Do not use on a production instance.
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
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/paiementfourn.class.php';
dol_include_once('/embelcotax/class/embelcotaxbeneficiary.class.php');

$mode = $argv[1] ?? '';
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
$kept = array();
foreach ((array) $conf->modules_parts['triggers'] as $mod => $path) {
	if (strpos((string) $path, '/custom/') === false) {
		$kept[$mod] = $path;
	}
}
$conf->modules_parts['triggers'] = $kept;

/**
 * Ids of the demo suppliers.
 *
 * @return int[]
 */
function demoSocids()
{
	global $db, $conf;
	$out = array();
	$resql = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "societe WHERE nom LIKE 'TEST-BCT %' AND entity = " . (int) $conf->entity);
	while ($resql && ($o = $db->fetch_object($resql))) {
		$out[] = (int) $o->rowid;
	}
	return $out;
}

if ($mode === 'delete') {
	$socids = demoSocids();
	$db->begin();
	$ok = true;
	if (!empty($socids)) {
		$in = implode(',', $socids);
		// Payments, invoices (lines, extrafields, links), third parties.
		$pays = array();
		$r = $db->query("SELECT DISTINCT pf.fk_paiementfourn FROM " . MAIN_DB_PREFIX . "paiementfourn_facturefourn as pf INNER JOIN " . MAIN_DB_PREFIX . "facture_fourn as f ON f.rowid = pf.fk_facturefourn WHERE f.fk_soc IN (" . $in . ")");
		while ($r && ($o = $db->fetch_object($r))) {
			$pays[] = (int) $o->fk_paiementfourn;
		}
		$invs = array();
		$r = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "facture_fourn WHERE fk_soc IN (" . $in . ")");
		while ($r && ($o = $db->fetch_object($r))) {
			$invs[] = (int) $o->rowid;
		}
		if (!empty($pays)) {
			$p = implode(',', $pays);
			$ok = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "paiementfourn_facturefourn WHERE fk_paiementfourn IN (" . $p . ")") && $ok;
			$ok = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "bank_url WHERE type = 'payment_supplier' AND url_id IN (" . $p . ")") && $ok;
			$ok = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "paiementfourn WHERE rowid IN (" . $p . ")") && $ok;
		}
		if (!empty($invs)) {
			$i = implode(',', $invs);
			$ok = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "societe_remise_except WHERE fk_invoice_supplier_source IN (" . $i . ") OR fk_invoice_supplier IN (" . $i . ")") && $ok;
			$ok = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "facture_fourn_det_extrafields WHERE fk_object IN (SELECT rowid FROM " . MAIN_DB_PREFIX . "facture_fourn_det WHERE fk_facture_fourn IN (" . $i . "))") && $ok;
			$ok = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "facture_fourn_det WHERE fk_facture_fourn IN (" . $i . ")") && $ok;
			$ok = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "facture_fourn_extrafields WHERE fk_object IN (" . $i . ")") && $ok;
			$ok = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "element_element WHERE (sourcetype = 'invoice_supplier' AND fk_source IN (" . $i . ")) OR (targettype = 'invoice_supplier' AND fk_target IN (" . $i . "))") && $ok;
			$ok = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "facture_fourn WHERE rowid IN (" . $i . ")") && $ok;
		}
		$ok = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "embelcotax_fiche WHERE fk_soc IN (" . $in . ")") && $ok;
		$ok = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "embelcotax_beneficiary WHERE fk_soc IN (" . $in . ")") && $ok;
		foreach ($socids as $id) {
			$s = new Societe($db);
			if ($s->fetch($id) > 0 && $s->delete($id, $user, 0) <= 0) {
				echo "Cannot delete third party " . $id . ": " . $s->error . "\n";
				$ok = false;
			}
		}
	}
	if ($ok) {
		$db->commit();
		echo "Deleted " . count($socids) . " demo suppliers.\n";
		exit(0);
	}
	$db->rollback();
	echo "Error, nothing deleted: " . $db->lasterror() . "\n";
	exit(1);
}

if ($mode !== 'create') {
	echo "Usage: demo_fixtures.php create|delete [--year=2026]\n";
	exit(2);
}
if (!empty(demoSocids())) {
	echo "Demo data already present: run 'delete' first.\n";
	exit(1);
}

$db->begin();
$n = 0;
function supplier($name, $country, $vat, $private, $address, $zip, $town)
{
	global $db, $user;
	$s = new Societe($db);
	$s->name = $name;
	$s->fournisseur = 1;
	$s->code_fournisseur = 'auto';
	$s->client = 0;
	$s->country_id = (int) getCountry($country, '3');
	$s->address = $address;
	$s->zip = $zip;
	$s->town = $town;
	$s->tva_intra = $vat;
	$s->tva_assuj = $vat !== '' ? 1 : 0;
	if ($private) {
		$s->typent_id = (int) dol_getIdFromCode($db, 'TE_PRIVATE', 'c_typent', 'code', 'id');
	}
	$id = $s->create($user);
	if ($id <= 0) {
		throw new Exception('supplier ' . $name . ': ' . $s->error);
	}
	return $id;
}
function invoice($socid, $date, array $lines, $paid = 0.0, $paydate = 0)
{
	global $db, $user, $n;
	$n++;
	$f = new FactureFournisseur($db);
	$f->socid = $socid;
	$f->ref_supplier = 'TEST-BCT-' . $n;
	$f->date = $date;
	$f->cond_reglement_id = 1;
	$id = $f->create($user);
	if ($id <= 0) {
		throw new Exception('invoice: ' . $f->error);
	}
	foreach ($lines as $l) {
		$f->addline($l[0], $l[1], $l[2], 0, 0, 1, 0, 0, 0, 0, $l[3] ?? 0, 0, 'HT', 1, -1, 1);
	}
	$f->fetch($id);
	if ($f->validate($user, 'TEST-BCT-SI' . sprintf('%03d', $n), 0, 1) <= 0) {
		throw new Exception('validate: ' . $f->error);
	}
	$f->fetch($id);
	if ($paid > 0) {
		$p = new PaiementFourn($db);
		$p->datepaye = $paydate;
		$p->amounts = array($id => $paid);
		$p->multicurrency_amounts = array($id => $paid);
		$p->multicurrency_code = array($id => $f->multicurrency_code ?: 'EUR');
		$p->multicurrency_tx = array($id => $f->multicurrency_tx ?: 1);
		$p->paiementid = (int) dol_getIdFromCode($db, 'VIR', 'c_paiement', 'code', 'id', 1);
		$p->num_payment = 'TEST-BCT';
		if ($p->create($user, 1) <= 0) {
			throw new Exception('payment: ' . $p->error);
		}
	}
	return $f;
}
function benef($socid, array $fields)
{
	global $db, $user;
	$b = new EmbelcotaxBeneficiary($db);
	$b->fetchBySoc($socid);
	foreach ($fields as $k => $v) {
		$b->$k = $v;
	}
	$b->save($user);
}
try {
	$d = function ($m, $day, $y = null) use ($year) {
		return dol_mktime(12, 0, 0, $m, $day, $y ?: $year);
	};
	$acc = (int) dol_getIdFromCode($db, '61320', 'accounting_account', 'account_number', 'rowid');
	$s1 = supplier('TEST-BCT Dr Martine Lambert', 'BE', '', true, 'Rue des Tilleuls 12', '5000', 'Namur');
	invoice($s1, $d(2, 14), array(array('Consultations médecine du travail', 1450, 0)), 1450, $d(3, 1));
	invoice($s1, $d(9, 20), array(array('Visites médicales', 980, 0)), 0);
	benef($s1, array('subject' => 'yes', 'kind' => 'person', 'rubric' => 'b', 'ssin' => '99090999997', 'firstname' => 'Martine', 'lastname' => 'Lambert', 'profession' => 'Médecin'));

	$s2 = supplier('TEST-BCT Assurances Peeters', 'BE', '', true, 'Kerkstraat 8', '9000', 'Gent');
	invoice($s2, $d(5, 3), array(array('Commission courtage', 2300, 0, $acc)), 2300, $d(5, 30));
	benef($s2, array('subject' => 'yes', 'kind' => 'person', 'rubric' => 'a', 'firstname' => 'Pieter', 'lastname' => 'Peeters', 'profession' => 'Intermédiaire d\'assurances'));

	$s3 = supplier('TEST-BCT Formation Horizon ASBL', 'BE', '', false, 'Avenue Louise 54', '1050', 'Ixelles');
	invoice($s3, $d(4, 11), array(array('Formation des équipes', 3200, 0)), 3200, $d(4, 30));
	benef($s3, array('subject' => 'yes', 'kind' => 'organisation', 'rubric' => 'a', 'cbe' => '0886886638'));

	$s4 = supplier('TEST-BCT Studio Swiss Design', 'CH', 'CHE123456789', false, 'Bahnhofstrasse 1', '8001', 'Zürich');
	invoice($s4, $d(6, 18), array(array('Création graphique', 1800, 0)), 900, $d(7, 15));
	benef($s4, array('subject' => 'yes', 'kind' => 'organisation', 'rubric' => 'a'));

	$s5 = supplier('TEST-BCT Julie Renard', 'BE', '', true, 'Rue Haute 3', '1000', 'Bruxelles');
	invoice($s5, $d(12, 5), array(array('Voyage incentive offert', 1200, 21)), 1452, $d(12, 10));
	benef($s5, array('subject' => 'yes', 'kind' => 'person', 'rubric' => 'c', 'firstname' => 'Julie', 'lastname' => 'Renard', 'nature_c' => 'Voyage'));

	$s6 = supplier('TEST-BCT Petit dépannage', 'BE', '', true, 'Rue Neuve 1', '4000', 'Liège');
	invoice($s6, $d(3, 3), array(array('Dépannage', 180, 0)), 180, $d(3, 10));
	benef($s6, array('subject' => 'yes', 'kind' => 'person', 'rubric' => 'b', 'lastname' => 'Dépanneur'));

	$s7 = supplier('TEST-BCT Logiciels SAS', 'FR', 'FR83813952082', false, '1 rue de Rivoli', '75004', 'Paris');
	invoice($s7, $d(1, 10), array(array('Abonnement logiciel', 2400, 20)), 2880, $d(1, 20));

	$s8 = supplier('TEST-BCT Traduction Dubois', 'BE', '', true, 'Rue du Moulin 9', '1300', 'Wavre');
	invoice($s8, $d(10, 2), array(array('Traductions', 640, 0)), 640, $d(10, 20));

	$db->commit();
	echo "Demo data created for " . $year . " (8 suppliers TEST-BCT).\n";
} catch (Throwable $e) {
	$db->rollback();
	echo "Error, nothing created: " . $e->getMessage() . "\n";
	exit(1);
}
