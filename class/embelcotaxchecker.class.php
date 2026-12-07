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
 * \file    class/embelcotaxchecker.class.php
 * \ingroup embelcotax
 * \brief   Completeness checks of the debtor, the contact and the
 *          beneficiaries before a Belcotax file is produced. Pure logic.
 *
 * Minimal data (Belcotax-on-web 2.0 FAQ and brochure § 6.1.1, blocking):
 *   debtor person:            national number AND name, street, zip, town, country
 *   debtor organisation:      BCE number AND street, zip, town, country
 *   beneficiary person:       national number OR (name, street, zip, town, country)
 *   beneficiary organisation: BCE number OR (street, zip, town, country)
 * The BCE number is required for a Belgian organisation and for a person
 * who has one (self-employed, liberal profession) (brochure § 3.6).
 *
 * Each anomaly: array(code, level) where level is 'error' (blocking) or
 * 'warning'. Codes are translation keys prefixed with "EBTAnomaly".
 */

dol_include_once('/embelcotax/class/embelcotaxidentifiers.class.php');
dol_include_once('/embelcotax/class/embelcotaxcountry.class.php');

class EmbelcotaxChecker
{
	const ERROR = 'error';
	const WARNING = 'warning';

	/**
	 * @param string $code  Code
	 * @param string $level Level
	 * @return array{code:string,level:string}
	 */
	private static function a($code, $level)
	{
		return array('code' => $code, 'level' => $level);
	}

	/**
	 * Is the address complete (street, zip, town and a known country code)?
	 *
	 * @param array<string,mixed> $e        Entity data
	 * @param string              $overrides Country code overrides
	 * @return bool
	 */
	public static function hasFullAddress(array $e, $overrides = '')
	{
		foreach (array('street', 'zip', 'town') as $f) {
			if (trim((string) ($e[$f] ?? '')) === '') {
				return false;
			}
		}
		return EmbelcotaxCountry::insCode((string) ($e['country_iso'] ?? ''), $overrides) !== '';
	}

	/**
	 * Checks common to the identifiers of an entity.
	 *
	 * @param array<string,mixed> $e Entity data
	 * @return array<int,array{code:string,level:string}>
	 */
	private static function identifierChecks(array $e)
	{
		$out = array();
		$isPerson = (($e['kind'] ?? '') === 'person');
		$ssin = EmbelcotaxIdentifiers::digits($e['ssin'] ?? '');
		if ($ssin !== '' && !EmbelcotaxIdentifiers::isValidSsin($ssin)) {
			$out[] = self::a('InvalidSsin', self::ERROR);
		}
		$cbeRaw = trim((string) ($e['cbe'] ?? ''));
		if ($cbeRaw !== '' && !EmbelcotaxIdentifiers::isValidCbe($cbeRaw, !$isPerson)) {
			$out[] = self::a('InvalidCbe', self::ERROR);
		}
		$tin = EmbelcotaxIdentifiers::normalizeTin($e['tin'] ?? '');
		if ($tin !== '' && $ssin !== '' && $tin === $ssin) {
			$out[] = self::a('TinEqualsSsin', self::ERROR);
		}
		if (!$isPerson && trim((string) ($e['vat'] ?? '')) !== '' && EmbelcotaxIdentifiers::normalizeVat($e['vat'], (string) ($e['country_iso'] ?? '')) === '') {
			$out[] = self::a('InvalidVat', self::WARNING);
		}
		// An address is sent as soon as one of its parts is known, and Belcotax requires its country code.
		$hasAddressPart = false;
		foreach (array('street', 'number', 'box', 'zip', 'town') as $f) {
			$hasAddressPart = $hasAddressPart || trim((string) ($e[$f] ?? '')) !== '';
		}
		if ($hasAddressPart && EmbelcotaxCountry::insCode((string) ($e['country_iso'] ?? ''), (string) ($e['country_overrides'] ?? '')) === '') {
			$out[] = self::a('UnknownCountryCode', self::ERROR);
		}
		if (function_exists('mb_strlen') && mb_strlen(trim((string) ($e['street'] ?? '')), 'UTF-8') > 100) {
			$out[] = self::a('StreetTooLong', self::WARNING);
		}
		return $out;
	}

	/**
	 * Debtor (the company that files).
	 *
	 * @param array<string,mixed> $e kind, name, cbe, ssin, firstname, lastname, street, zip, town, country_iso
	 * @return array<int,array{code:string,level:string}>
	 */
	public static function checkDebtor(array $e)
	{
		$out = self::identifierChecks($e);
		$ov = (string) ($e['country_overrides'] ?? '');
		if (($e['kind'] ?? '') === 'person') {
			if (EmbelcotaxIdentifiers::digits($e['ssin'] ?? '') === '') {
				$out[] = self::a('DebtorSsinMissing', self::ERROR);
			}
			if (trim((string) ($e['lastname'] ?? '')) === '' && trim((string) ($e['name'] ?? '')) === '') {
				$out[] = self::a('DebtorNameMissing', self::ERROR);
			}
		} else {
			if (EmbelcotaxIdentifiers::normalizeCbe($e['cbe'] ?? '') === '') {
				$out[] = self::a('DebtorCbeMissing', self::ERROR);
			}
			if (trim((string) ($e['name'] ?? '')) === '') {
				$out[] = self::a('DebtorNameMissing', self::ERROR);
			}
		}
		if (!self::hasFullAddress($e, $ov)) {
			$out[] = self::a('DebtorAddressIncomplete', self::ERROR);
		}
		return $out;
	}

	/**
	 * Contact person of the sender.
	 *
	 * @param array<string,mixed> $c email, lang, phones
	 * @return array<int,array{code:string,level:string}>
	 */
	public static function checkContact(array $c)
	{
		$out = array();
		if (!preg_match('/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/', trim((string) ($c['email'] ?? '')))) {
			$out[] = self::a('ContactEmailMissing', self::ERROR);
		}
		if (!in_array($c['lang'] ?? '', array('fr', 'nl', 'de'), true)) {
			$out[] = self::a('ContactLangInvalid', self::ERROR);
		}
		foreach (array('phone_mobile', 'phone_fixed') as $p) {
			if (trim((string) ($c[$p] ?? '')) !== '' && EmbelcotaxIdentifiers::phoneE164($c[$p]) === '') {
				$out[] = self::a('ContactPhoneInvalid', self::WARNING);
			}
		}
		return $out;
	}

	/**
	 * Beneficiary of a form, with its amounts.
	 *
	 * @param array<string,mixed> $e       kind, name, firstname, lastname, ssin, cbe, vat, tin, address, country_iso, profession, nature_c
	 * @param array<string,float> $amounts a, b, c, d
	 * @return array<int,array{code:string,level:string}>
	 */
	public static function checkBeneficiary(array $e, array $amounts = array())
	{
		$out = self::identifierChecks($e);
		$ov = (string) ($e['country_overrides'] ?? '');
		$isPerson = (($e['kind'] ?? '') === 'person');
		$country = strtoupper((string) ($e['country_iso'] ?? ''));
		$hasAddress = self::hasFullAddress($e, $ov);
		if (!in_array($e['kind'] ?? '', array('person', 'organisation'), true)) {
			$out[] = self::a('KindMissing', self::ERROR);
		}
		if ($isPerson) {
			$hasSsin = EmbelcotaxIdentifiers::digits($e['ssin'] ?? '') !== '';
			$hasName = trim((string) ($e['lastname'] ?? '')) !== '' || trim((string) ($e['name'] ?? '')) !== '';
			if (!$hasSsin && !($hasName && $hasAddress)) {
				$out[] = self::a('PersonIdentificationMissing', self::ERROR);
			} elseif (!$hasSsin && $country === 'BE') {
				// Mandatory on every tax form at the latest from 01/01/2028 (law of 12/05/2024).
				$out[] = self::a('SsinRecommended', self::WARNING);
			}
			if (trim((string) ($e['firstname'] ?? '')) === '') {
				$out[] = self::a('FirstnameMissing', self::WARNING);
			}
		} else {
			$hasCbe = EmbelcotaxIdentifiers::normalizeCbe($e['cbe'] ?? '') !== '';
			if (!$hasCbe && !$hasAddress) {
				$out[] = self::a('OrganisationIdentificationMissing', self::ERROR);
			}
			if (!$hasCbe && $country === 'BE') {
				$out[] = self::a('BelgianOrganisationCbeMissing', self::ERROR);
			}
		}
		if (!$hasAddress) {
			$out[] = self::a('AddressIncomplete', self::WARNING);
		}
		if (round((float) ($amounts['c'] ?? 0), 2) > 0 && trim((string) ($e['nature_c'] ?? '')) === '') {
			$out[] = self::a('BenefitNatureMissing', self::ERROR);
		}
		if ($isPerson && round((float) ($amounts['b'] ?? 0), 2) > 0 && trim((string) ($e['profession'] ?? '')) === '') {
			$out[] = self::a('ProfessionMissing', self::WARNING);
		}
		if (!$isPerson && round((float) ($amounts['b'] ?? 0), 2) > 0) {
			// Fees of companies (liberal professions included) belong to rubric a.
			$out[] = self::a('FeesToCompany', self::WARNING);
		}
		return $out;
	}

	/**
	 * @param array<int,array{code:string,level:string}> $anomalies Anomalies
	 * @return bool True when at least one anomaly is blocking
	 */
	public static function hasBlocking(array $anomalies)
	{
		foreach ($anomalies as $a) {
			if ($a['level'] === self::ERROR) {
				return true;
			}
		}
		return false;
	}
}
