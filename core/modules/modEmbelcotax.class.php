<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 */

// Not a page: nothing to run when the file is requested directly.
if (!defined('DOL_VERSION') && PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit;
}

/**
 * \defgroup embelcotax Module emBelcotax
 * \brief    Belgian 281.50 tax forms (fees, commissions, benefits in kind)
 *           prepared from supplier invoices, Belcotax-on-web file.
 *
 * \file     core/modules/modEmbelcotax.class.php
 * \ingroup  embelcotax
 * \brief    Descriptor of module emBelcotax.
 */

include_once DOL_DOCUMENT_ROOT . '/core/modules/DolibarrModules.class.php';

class modEmbelcotax extends DolibarrModules
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;

		$this->db = $db;

		$this->numero = 491416;
		$this->rights_class = 'embelcotax';
		$this->family = 'financial';
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'Belgian 281.50 tax forms (fees, commissions, benefits in kind) from supplier invoices, Belcotax-on-web file';
		$this->descriptionlong = 'Prepares the 281.50 forms from supplier invoices: beneficiaries selected supplier by supplier, amounts per rubric (credit notes deducted, VAT excluded except benefits in kind), amount paid in the year, 250 EUR threshold, traced manual adjustments, identifier checks, JSON Lines file for Belcotax-on-web 2.0 checked against the official schemas, CSV and PDF summaries, frozen declarations and corrective files.';
		$this->editor_name = 'E-dem SRL';
		$this->editor_url = 'https://www.e-dem.com';

		// Keep in sync with EmbelcotaxMigrations::MODULE_VERSION, ActionsEmbelcotax and VERSION.
		$this->version = '1.1.0';
		$this->const_name = 'MAIN_MODULE_' . strtoupper($this->name);
		$this->picto = 'fa-file-invoice-dollar';
		$this->url_last_version = $this->edemVersionCheckUrl('https://www.e-dem.com/dolibarr/embelcotax/last_version.php');

		$this->module_parts = array(
			'triggers' => 0,
			// 'all' is needed by the automatic migration (printCommonFooter on every page).
			'hooks' => array('all', 'main'),
			'models' => 0,
			'css' => array(),
			'js' => array(),
			'menus' => 0,
			'tpl' => 0,
			'moduleforexternal' => 0,
		);

		$this->dirs = array('/embelcotax/temp');
		$this->config_page_url = array('setup.php@embelcotax');

		$this->hidden = false;
		$this->depends = array('modSociete', 'modFournisseur');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('embelcotax@embelcotax');

		$this->phpmin = array(8, 1);
		$this->need_dolibarr_version = array(21, 0);

		// [name, type, value, note, visible, entity, deleteonunactive]
		$this->const = array(
			array('EMBELCOTAX_THRESHOLD', 'chaine', '250', 'Threshold per beneficiary and per year (EUR)', 0, 'current', 0),
			array('EMBELCOTAX_ONLY_MAPPED', 'chaine', '0', 'Only supplier invoice lines matching a rule are retained', 0, 'current', 0),
			array('EMBELCOTAX_FICHE_SCHEMA', 'chaine', 'urn:f:d:{YEAR}:50:2', 'Belcotax schema id of the 281.50 form', 0, 'current', 0),
		);

		if (!isset($conf->embelcotax) || !isset($conf->embelcotax->enabled)) {
			$conf->embelcotax = new stdClass();
			$conf->embelcotax->enabled = 0;
		}

		$this->tabs = array(
			'thirdparty:+embelcotax:Belcotax:embelcotax@embelcotax:$user->hasRight("embelcotax", "read"):/embelcotax/beneficiary.php?socid=__ID__',
		);

		$this->dictionaries = array();
		$this->boxes = array();
		$this->cronjobs = array();

		// Permissions: (int)($this->numero . 'NN')
		$this->rights = array();
		$r = 0;
		$this->rights[$r] = array((int) ($this->numero . '01'), 'Read 281.50 forms and Belcotax data of suppliers', 'r', 0, 'read', '');
		$r++;
		$this->rights[$r] = array((int) ($this->numero . '02'), 'Edit Belcotax data of suppliers and adjust 281.50 forms', 'w', 0, 'write', '');
		$r++;
		$this->rights[$r] = array((int) ($this->numero . '03'), 'Validate 281.50 declarations and mark them as sent (downloading the file also needs the sensitive data permission)', 'w', 0, 'declare', '');
		$r++;
		$this->rights[$r] = array((int) ($this->numero . '04'), 'Set up emBelcotax', 'w', 0, 'setup', '');
		$r++;
		$this->rights[$r] = array((int) ($this->numero . '05'), 'See and edit national register numbers (sensitive data)', 'r', 0, 'sensitive', '');

		// Menus (left menu of Billing).
		$this->menu = array();
		$r = 0;
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing',
			'type' => 'left',
			'titre' => 'BelcotaxMenu',
			'prefix' => img_picto('', 'fa-file-invoice-dollar', 'class="pictofixedwidth"'),
			'mainmenu' => 'billing',
			'leftmenu' => 'embelcotax',
			'url' => '/embelcotax/index.php',
			'langs' => 'embelcotax@embelcotax',
			'position' => 1100 + $r,
			'enabled' => 'isModEnabled("embelcotax")',
			'perms' => '$user->hasRight("embelcotax", "read")',
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=embelcotax',
			'type' => 'left',
			'titre' => 'BelcotaxDeclarations',
			'mainmenu' => 'billing',
			'leftmenu' => 'embelcotax_decl',
			'url' => '/embelcotax/index.php',
			'langs' => 'embelcotax@embelcotax',
			'position' => 1100 + $r,
			'enabled' => 'isModEnabled("embelcotax")',
			'perms' => '$user->hasRight("embelcotax", "read")',
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=embelcotax',
			'type' => 'left',
			'titre' => 'BelcotaxCandidates',
			'mainmenu' => 'billing',
			'leftmenu' => 'embelcotax_candidates',
			'url' => '/embelcotax/candidates.php',
			'langs' => 'embelcotax@embelcotax',
			'position' => 1100 + $r,
			'enabled' => 'isModEnabled("embelcotax")',
			'perms' => '$user->hasRight("embelcotax", "read")',
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=embelcotax',
			'type' => 'left',
			'titre' => 'Setup',
			'mainmenu' => 'billing',
			'leftmenu' => 'embelcotax_setup',
			'url' => '/embelcotax/admin/setup.php',
			'langs' => 'admin',
			'position' => 1100 + $r,
			'enabled' => 'isModEnabled("embelcotax")',
			'perms' => '$user->hasRight("embelcotax", "setup")',
			'target' => '',
			'user' => 0,
		);
	}

	/**
	 * Called when the module is enabled: tables, constants, rights, menus,
	 * then every migration (idempotent).
	 *
	 * @param string $options Options when enabling module ('', 'noboxes')
	 * @return int 1 if OK, 0 if KO
	 */
	public function init($options = '')
	{
		$result = $this->_load_tables('/embelcotax/sql/');
		if ($result < 0) {
			return -1;
		}

		dol_include_once('/embelcotax/class/embelcotaxmigrations.class.php');
		$res = EmbelcotaxMigrations::createHelper($this->db)->forceRunAll();
		if (!empty($res['errors'])) {
			dol_syslog('embelcotax: init migrations: ' . implode(' | ', $res['errors']), LOG_ERR);
		}

		return $this->_init(array(), $options);
	}

	/**
	 * Called when the module is disabled. Data, tables and settings are kept.
	 *
	 * @param string $options Options
	 * @return int 1 if OK, 0 if KO
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}

	/**
	 * Build the version-check URL called by Dolibarr (Setup > Modules > "Check for updates").
	 * Adds anonymous usage statistics (E-dem telemetry protocol v1): module, Dolibarr and PHP versions,
	 * plus one-way hashes identifying the installation. No personal data, no network call, no SQL.
	 *
	 * @param string $baseUrl Version file URL
	 * @return string
	 */
	private function edemVersionCheckUrl($baseUrl)
	{
		try {
			global $conf, $dolibarr_main_prod;
			$secret = '';
			$src = 'u';
			if (is_object($conf) && isset($conf->file) && !empty($conf->file->instance_unique_id)) {
				$secret = (string) $conf->file->instance_unique_id;
			}
			if ($secret === '') {
				// Old installation without instance_unique_id: fall back on its paths
				$secret = (defined('DOL_DOCUMENT_ROOT') ? DOL_DOCUMENT_ROOT : '').'|'.(defined('DOL_DATA_ROOT') ? DOL_DATA_ROOT : '');
				$src = 'p';
			}
			$host = defined('DOL_MAIN_URL_ROOT') ? strtolower((string) parse_url(DOL_MAIN_URL_ROOT, PHP_URL_HOST)) : '';
			$params = array(
				't' => 1,
				'v' => (string) $this->version,
				'dv' => defined('DOL_VERSION') ? DOL_VERSION : '',
				'php' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
				'iid' => substr(hash('sha256', 'edem-telemetry-v1|'.$secret), 0, 32),
				'hid' => substr(hash('sha256', 'edem-telemetry-v1|'.$secret.'|'.$host), 0, 32),
				'src' => $src,
				'env' => empty($dolibarr_main_prod) ? 'dev' : 'prod',
			);
			return $baseUrl.'?'.http_build_query($params, '', '&');
		} catch (\Throwable $e) {
			return $baseUrl;
		}
	}
}
