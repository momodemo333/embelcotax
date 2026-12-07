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
 * \file    class/actions_embelcotax.class.php
 * \ingroup embelcotax
 * \brief   Hooks of emBelcotax: printCommonFooter runs the automatic
 *          database migration after a file-only update.
 */

class ActionsEmbelcotax
{
	/** @var DoliDB */
	public $db;

	/** @var string */
	public $error = '';

	/** @var string[] */
	public $errors = array();

	/** @var array<string,mixed> */
	public $results = array();

	/** @var string */
	public $resprints = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Automatic migration after an update of the module files.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject|null   $object     Object
	 * @param string              $action     Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function printCommonFooter($parameters, &$object, &$action, $hookmanager)
	{
		global $user;
		if (!isModEnabled('embelcotax') || !is_object($user) || empty($user->id)) {
			return 0;
		}
		// Literal version first: no class loaded on every page once up to date.
		if (getDolGlobalString('EMBELCOTAX_DB_VERSION') !== '1.1.0') {
			dol_include_once('/embelcotax/class/embelcotaxmigrations.class.php');
			if (getDolGlobalString('EMBELCOTAX_DB_VERSION') !== EmbelcotaxMigrations::MODULE_VERSION) {
				EmbelcotaxMigrations::runIfNeeded($this->db);
			}
		}
		return 0;
	}
}
