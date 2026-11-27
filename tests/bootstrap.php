<?php
/* Bootstrap of the emBelcotax unit tests.
 *
 * Loads only the pure-logic classes (identifiers, countries, aggregation,
 * JSON Lines, schema validation, checks) with minimal Dolibarr stubs: no
 * database, no main.inc.php.
 */

define('EMBELCOTAX_MODULE_DIR', dirname(__DIR__));

if (!function_exists('dol_include_once')) {
	/**
	 * Stub: '/embelcotax/class/x.php' => <module>/class/x.php.
	 *
	 * @param string $relpath Dolibarr relative path
	 * @return bool
	 */
	function dol_include_once($relpath)
	{
		$relpath = ltrim((string) $relpath, '/');
		if (strpos($relpath, 'embelcotax/') !== 0) {
			return false;
		}
		$file = EMBELCOTAX_MODULE_DIR . '/' . substr($relpath, strlen('embelcotax/'));
		if (!is_file($file)) {
			return false;
		}
		return (bool) include_once $file;
	}
}

require_once EMBELCOTAX_MODULE_DIR . '/class/embelcotaxidentifiers.class.php';
require_once EMBELCOTAX_MODULE_DIR . '/class/embelcotaxcountry.class.php';
require_once EMBELCOTAX_MODULE_DIR . '/class/embelcotaxaggregator.class.php';
require_once EMBELCOTAX_MODULE_DIR . '/class/embelcotaxjsonl.class.php';
require_once EMBELCOTAX_MODULE_DIR . '/class/embelcotaxschemavalidator.class.php';
require_once EMBELCOTAX_MODULE_DIR . '/class/embelcotaxchecker.class.php';
