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
 * \file    class/embelcotaxidentifiers.class.php
 * \ingroup embelcotax
 * \brief   Belgian identifiers used by Belcotax: national register number
 *          (SSIN), enterprise number (BCE/KBO), VAT number, phone numbers.
 *          Pure functions, no database.
 */

class EmbelcotaxIdentifiers
{
	/** Countries whose VAT-registered suppliers are covered by the "regular invoice" exemption (EU + NO, IS, LI). */
	const EEA_COUNTRIES = array(
		'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT',
		'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
		'NO', 'IS', 'LI',
	);

	/**
	 * Keep digits only.
	 *
	 * @param string|null $value Raw value
	 * @return string
	 */
	public static function digits($value)
	{
		return preg_replace('/\D+/', '', (string) $value);
	}

	/**
	 * Check a Belgian national register number or bis number (11 digits).
	 *
	 * Check digits = 97 - (first 9 digits mod 97); for people born from 2000
	 * the 9 digits are prefixed with "2". The century cannot be read from the
	 * number, so both formulas are tried. The format must also match the
	 * pattern of the official Belcotax schema.
	 *
	 * @param string|null $value Number, with or without separators
	 * @return bool
	 */
	public static function isValidSsin($value)
	{
		$n = self::digits($value);
		if (!preg_match('/^[0-9]{2}(0[0-9]|1[0-2]|2[0-9]|3[0-2]|4[0-9]|5[0-2])([0-2][0-9]|3[01])[0-9]{3}([0-8][0-9]|[9][0-7])$/', $n)) {
			return false;
		}
		$base = substr($n, 0, 9);
		$check = (int) substr($n, 9, 2);
		if (97 - ((int) $base % 97) === $check) {
			return true;
		}
		return 97 - ((int) ('2' . $base) % 97) === $check;
	}

	/**
	 * Format a national number for display (00.00.00-000.00).
	 *
	 * @param string|null $value Number
	 * @param bool        $mask  Hide all but the last 2 digits
	 * @return string
	 */
	public static function formatSsin($value, $mask = false)
	{
		$n = self::digits($value);
		if (strlen($n) !== 11) {
			return (string) $value;
		}
		if ($mask) {
			return '••.••.••-•••.' . substr($n, 9, 2);
		}
		return substr($n, 0, 2) . '.' . substr($n, 2, 2) . '.' . substr($n, 4, 2) . '-' . substr($n, 6, 3) . '.' . substr($n, 9, 2);
	}

	/**
	 * Normalise a Belgian enterprise number: digits only, 10 digits (a
	 * leading 0 is added to the old 9-digit form). "BE" prefix and dots are
	 * removed.
	 *
	 * @param string|null $value Raw value (0123.456.789, BE0123456789, 123456789…)
	 * @return string Empty string when it cannot be a BCE number
	 */
	public static function normalizeCbe($value)
	{
		$v = strtoupper(trim((string) $value));
		if ($v === '') {
			return '';
		}
		if (preg_match('/^[A-Z]{2}/', $v) && strpos($v, 'BE') !== 0) {
			return '';
		}
		$n = self::digits($v);
		if (strlen($n) === 9) {
			$n = '0' . $n;
		}
		return strlen($n) === 10 ? $n : '';
	}

	/**
	 * Check a Belgian enterprise number (10 digits, first digit 0 or 1,
	 * 97 - (first 8 digits mod 97) = last 2 digits).
	 *
	 * @param string|null $value      Number (any separators)
	 * @param bool        $allowForeign Also accept the 9xxxxxxxxx numbers given by the FPS to foreign organisations (no check digits)
	 * @return bool
	 */
	public static function isValidCbe($value, $allowForeign = false)
	{
		$n = self::normalizeCbe($value);
		if ($n === '') {
			return false;
		}
		if ($n[0] === '9') {
			return $allowForeign;
		}
		if ($n[0] !== '0' && $n[0] !== '1') {
			return false;
		}
		return 97 - ((int) substr($n, 0, 8) % 97) === (int) substr($n, 8, 2);
	}

	/**
	 * Format a BCE number for display (0123.456.789).
	 *
	 * @param string|null $value Number
	 * @return string
	 */
	public static function formatCbe($value)
	{
		$n = self::normalizeCbe($value);
		if ($n === '') {
			return (string) $value;
		}
		return substr($n, 0, 4) . '.' . substr($n, 4, 3) . '.' . substr($n, 7, 3);
	}

	/**
	 * Derive the BCE number from a Belgian VAT number (BE + enterprise number).
	 *
	 * @param string|null $vat VAT number
	 * @return string BCE number (10 digits) or ''
	 */
	public static function cbeFromVat($vat)
	{
		$v = strtoupper(preg_replace('/[\s.\-]+/', '', (string) $vat));
		if (strpos($v, 'BE') !== 0) {
			return '';
		}
		$n = self::normalizeCbe($v);
		return self::isValidCbe($n) ? $n : '';
	}

	/**
	 * VAT number in the Belcotax format: upper case, no spaces nor dots,
	 * country prefix. A Belgian number without prefix gets "BE".
	 *
	 * @param string|null $vat         Raw VAT number
	 * @param string      $countryCode ISO country of the third party
	 * @return string '' when unusable
	 */
	public static function normalizeVat($vat, $countryCode = '')
	{
		$v = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $vat));
		if ($v === '') {
			return '';
		}
		if (!preg_match('/^[A-Z]{2}/', $v)) {
			if ($countryCode === '') {
				return '';
			}
			// Greece uses EL as VAT prefix.
			$v = (strtoupper($countryCode) === 'GR' ? 'EL' : strtoupper($countryCode)) . $v;
		}
		if (!preg_match('/^[A-Z]{2}[A-Z0-9]+$/', $v) || strlen($v) > 25 || strlen($v) < 4) {
			return '';
		}
		return $v;
	}

	/**
	 * Foreign tax identification number in the Belcotax format (letters and digits).
	 *
	 * @param string|null $tin Raw value
	 * @return string
	 */
	public static function normalizeTin($tin)
	{
		return strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $tin));
	}

	/**
	 * Is the country in the EU, Norway, Iceland or Liechtenstein?
	 *
	 * @param string|null $iso2 ISO 3166-1 alpha-2 code
	 * @return bool
	 */
	public static function isEeaCountry($iso2)
	{
		$c = strtoupper((string) $iso2);
		if ($c === 'EL') {
			$c = 'GR';
		}
		return in_array($c, self::EEA_COUNTRIES, true);
	}

	/**
	 * Phone number in the E.164 form required by Belcotax (+ and 9 to 15 digits).
	 *
	 * @param string|null $phone          Raw number
	 * @param string      $defaultCountry Calling code used when the number has no international prefix (Belgium: 32)
	 * @return string '' when it cannot be converted
	 */
	public static function phoneE164($phone, $defaultCountry = '32')
	{
		$p = trim((string) $phone);
		if ($p === '') {
			return '';
		}
		$intl = (strpos($p, '+') === 0) || (strpos($p, '00') === 0);
		$d = self::digits($p);
		if (strpos($p, '00') === 0) {
			$d = substr($d, 2);
		}
		if (!$intl) {
			$d = $defaultCountry . ltrim($d, '0');
		}
		$e = '+' . $d;
		return preg_match('/^\+[0-9]{9,15}$/', $e) ? $e : '';
	}
}
