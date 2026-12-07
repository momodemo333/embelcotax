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
 * \file    class/embelcotaxcountry.class.php
 * \ingroup embelcotax
 * \brief   ISO 3166 alpha-2 country → 3-digit "INS" country code used in the
 *          addresses of Belcotax-on-web 2.0 (Belgium = 150).
 *
 * Table data/country-codes-ins.csv (built from annex 1 of the Belcotax 2025
 * brochure, duplicates of historical codes removed). Codes can be overridden
 * in the setup (EMBELCOTAX_COUNTRY_OVERRIDES = "XK=153,GB=112").
 */

class EmbelcotaxCountry
{
	/** @var array<string,string>|null */
	private static $map = null;

	/**
	 * Load the bundled table.
	 *
	 * @param string|null $file CSV file (tests)
	 * @return array<string,string> iso2 => ins
	 */
	public static function load($file = null)
	{
		if (self::$map !== null && $file === null) {
			return self::$map;
		}
		$file = $file ?: dirname(__DIR__) . '/data/country-codes-ins.csv';
		$map = array();
		$fh = @fopen($file, 'r');
		if ($fh) {
			$header = fgetcsv($fh, 0, ',', '"', '\\');
			while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
				if (count($row) >= 2 && preg_match('/^[A-Z]{2}$/', $row[0]) && preg_match('/^[0-9]{3}$/', $row[1])) {
					$map[$row[0]] = $row[1];
				}
			}
			fclose($fh);
		}
		self::$map = $map;
		return $map;
	}

	/**
	 * Parse the override setting ("XK=153, GB=112").
	 *
	 * @param string $setting Setting value
	 * @return array<string,string>
	 */
	public static function parseOverrides($setting)
	{
		$out = array();
		foreach (preg_split('/[\s,;]+/', (string) $setting) as $pair) {
			if (preg_match('/^([A-Za-z]{2})=([0-9]{3})$/', trim($pair), $m)) {
				$out[strtoupper($m[1])] = $m[2];
			}
		}
		return $out;
	}

	/**
	 * INS code of a country.
	 *
	 * @param string|null $iso2      ISO alpha-2 code
	 * @param string      $overrides Override setting
	 * @return string 3-digit code, '' when unknown
	 */
	public static function insCode($iso2, $overrides = '')
	{
		$iso2 = strtoupper(trim((string) $iso2));
		if ($iso2 === '') {
			return '';
		}
		$ov = self::parseOverrides($overrides);
		if (isset($ov[$iso2])) {
			return $ov[$iso2];
		}
		$map = self::load();
		return isset($map[$iso2]) ? $map[$iso2] : '';
	}
}
