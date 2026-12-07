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
 * \file    class/embelcotaxmigrations.class.php
 * \ingroup embelcotax
 * \brief   Versioned, idempotent setup of the database objects of emBelcotax.
 *
 * Dolibarr does not replay init() when module files are updated, so this is
 * also run from the printCommonFooter hook when the stored
 * EMBELCOTAX_DB_VERSION differs from MODULE_VERSION.
 *
 * MODULE_VERSION must be bumped together with $this->version of the
 * descriptor, the literal of ActionsEmbelcotax::printCommonFooter() and VERSION.
 */

dol_include_once('/embelcotax/class/embelcotaxmigrationhelper.class.php');

class EmbelcotaxMigrations
{
	/** Keep in sync with modEmbelcotax::$version */
	const MODULE_VERSION = '1.1.0';

	/** Tables of the module, in creation order */
	const TABLES = array('embelcotax_beneficiary', 'embelcotax_rule', 'embelcotax_declaration', 'embelcotax_fiche', 'embelcotax_log');

	/**
	 * @param DoliDB $db Database handler
	 * @return EmbelcotaxMigrationHelper
	 */
	public static function createHelper($db)
	{
		$helper = new EmbelcotaxMigrationHelper($db, 'embelcotax', self::MODULE_VERSION);
		$helper->addCallbackMigration('1.0.0', function ($db) {
			if (!self::ensureTables($db)) {
				throw new Exception('embelcotax migration step failed: tables');
			}
			return true;
		});
		$helper->addCallbackMigration('1.0.0', function ($db) {
			return self::ensureDefaultRules($db);
		});
		return $helper;
	}

	/**
	 * Run pending migrations once per request; stop automatic attempts after
	 * 3 failures for a version (the setup page can retry by hand).
	 *
	 * @param DoliDB $db Database handler
	 * @return void
	 */
	public static function runIfNeeded($db)
	{
		static $done = false;
		if ($done) {
			return;
		}
		$done = true;
		if (getDolGlobalString('EMBELCOTAX_DB_VERSION') === self::MODULE_VERSION) {
			return;
		}
		$failKey = 'EMBELCOTAX_MIGRATION_FAILED';
		$fails = getDolGlobalString($failKey);
		$count = (strpos($fails, self::MODULE_VERSION . ':') === 0) ? (int) substr($fails, strlen(self::MODULE_VERSION) + 1) : 0;
		if ($count >= 3) {
			return;
		}
		$result = self::createHelper($db)->migrateIfNeeded();
		if (!function_exists('dolibarr_set_const')) {
			require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
		}
		global $conf;
		if (!empty($result['errors'])) {
			dol_syslog('embelcotax: auto-migration errors: ' . implode(' | ', $result['errors']), LOG_ERR);
			dolibarr_set_const($db, $failKey, self::MODULE_VERSION . ':' . ($count + 1), 'chaine', 0, '', $conf->entity);
		} elseif ($count > 0) {
			dolibarr_del_const($db, $failKey, $conf->entity);
		}
	}

	/**
	 * Expected schema, for the diagnostic of the setup page.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function getExpectedSchema()
	{
		return array(
			'embelcotax_beneficiary' => array('fk_soc' => 'int', 'subject' => 'varchar', 'kind' => 'varchar', 'rubric' => 'varchar', 'ssin' => 'varchar', 'cbe' => 'varchar'),
			'embelcotax_rule' => array('rule_type' => 'varchar', 'rule_value' => 'varchar', 'rubric' => 'varchar'),
			'embelcotax_declaration' => array('year' => 'int', 'status' => 'smallint', 'file_hash' => 'varchar', 'sent_ref' => 'varchar'),
			'embelcotax_fiche' => array('fk_declaration' => 'int', 'fk_soc' => 'int', 'fiche_key' => 'varchar', 'amount_a' => 'double', 'amount_paid' => 'double', 'sent_json' => 'mediumtext'),
			'embelcotax_log' => array('fk_declaration' => 'int', 'action' => 'varchar'),
		);
	}

	/**
	 * @param DoliDB $db    Database handler
	 * @param string $table Table without prefix
	 * @return bool
	 */
	public static function tableExists($db, $table)
	{
		$resql = $db->query("SHOW TABLES LIKE '" . $db->escape(MAIN_DB_PREFIX . $table) . "'");
		return $resql && $db->num_rows($resql) > 0;
	}

	/**
	 * Create the module tables when missing (file-only upgrade path).
	 *
	 * @param DoliDB $db Database handler
	 * @return bool
	 */
	public static function ensureTables($db)
	{
		$dir = dol_buildpath('/embelcotax/sql/', 0);
		$ok = true;
		foreach (self::TABLES as $table) {
			if (self::tableExists($db, $table)) {
				continue;
			}
			foreach (array($dir . 'llx_' . $table . '.sql', $dir . 'llx_' . $table . '.key.sql') as $file) {
				$content = (string) @file_get_contents($file);
				$content = preg_replace('/^--.*$/m', '', $content);
				foreach (preg_split('/;\s*(\r?\n|$)/', $content) as $stmt) {
					$stmt = trim($stmt);
					if ($stmt === '') {
						continue;
					}
					$stmt = str_replace('llx_', MAIN_DB_PREFIX, $stmt);
					if (!$db->query($stmt)) {
						dol_syslog('embelcotax: ensureTables ' . $db->lasterror(), LOG_ERR);
						$ok = false;
					}
				}
			}
		}
		return $ok;
	}

	/**
	 * Default rules on a fresh install (Belgian minimum chart of accounts):
	 * 61320 commissions to third parties => a, 61321 fees of lawyers and
	 * experts => b. Only added when the entity has no rule at all, so a rule
	 * deleted by the user is not recreated.
	 *
	 * @param DoliDB $db Database handler
	 * @return bool
	 */
	public static function ensureDefaultRules($db)
	{
		global $conf;
		$resql = $db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "embelcotax_rule WHERE entity = " . (int) $conf->entity);
		if (!$resql) {
			return false;
		}
		$obj = $db->fetch_object($resql);
		if ((int) $obj->nb > 0 || getDolGlobalString('EMBELCOTAX_DEFAULT_RULES_DONE')) {
			return true;
		}
		$now = $db->idate(dol_now());
		$ok = true;
		foreach (array('61320' => 'a', '61321' => 'b') as $prefix => $rubric) {
			$ok = (bool) $db->query("INSERT INTO " . MAIN_DB_PREFIX . "embelcotax_rule (entity, rule_type, rule_value, rubric, date_creation) VALUES (" . (int) $conf->entity . ", 'account', '" . $db->escape($prefix) . "', '" . $rubric . "', '" . $now . "')") && $ok;
		}
		if (!function_exists('dolibarr_set_const')) {
			require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
		}
		dolibarr_set_const($db, 'EMBELCOTAX_DEFAULT_RULES_DONE', '1', 'chaine', 0, '', $conf->entity);
		return $ok;
	}
}
