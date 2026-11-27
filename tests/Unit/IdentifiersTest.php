<?php

use PHPUnit\Framework\TestCase;

class IdentifiersTest extends TestCase
{
	public function testSsinBornBefore2000()
	{
		$this->assertTrue(EmbelcotaxIdentifiers::isValidSsin('99090999997'));
		$this->assertTrue(EmbelcotaxIdentifiers::isValidSsin('99.09.09-999.97'));
		$this->assertFalse(EmbelcotaxIdentifiers::isValidSsin('99090999998'));
	}

	public function testSsinBornFrom2000UsesThePrefix2()
	{
		// 97 - (2000000001 mod 97) = 28
		$this->assertTrue(EmbelcotaxIdentifiers::isValidSsin('00000000128'));
		$this->assertFalse(EmbelcotaxIdentifiers::isValidSsin('00000000129'));
	}

	public function testSsinBisNumberAndFormat()
	{
		// Bis number: month + 20. 85250112345 -> base 852501123 => 97 - (852501123 mod 97)
		$base = '852501123';
		$check = str_pad((string) (97 - ((int) $base % 97)), 2, '0', STR_PAD_LEFT);
		$this->assertTrue(EmbelcotaxIdentifiers::isValidSsin($base . $check));
		$this->assertFalse(EmbelcotaxIdentifiers::isValidSsin('1234'));
		$this->assertFalse(EmbelcotaxIdentifiers::isValidSsin('85130112345'), 'month 13 is not allowed');
		$this->assertSame('99.09.09-999.97', EmbelcotaxIdentifiers::formatSsin('99090999997'));
		$this->assertSame('••.••.••-•••.97', EmbelcotaxIdentifiers::formatSsin('99090999997', true));
	}

	/**
	 * Enterprise numbers of the official Belcotax 2026 examples.
	 */
	public function testCbeOfficialExamples()
	{
		foreach (array('0308357159', '0308357753', '0886886638', '0503832450', '0308.357.159', 'BE0308357159', '308357159') as $n) {
			$this->assertTrue(EmbelcotaxIdentifiers::isValidCbe($n), $n);
		}
		$this->assertFalse(EmbelcotaxIdentifiers::isValidCbe('0308357158'));
		$this->assertFalse(EmbelcotaxIdentifiers::isValidCbe('2308357159'), 'first digit 2');
		$this->assertFalse(EmbelcotaxIdentifiers::isValidCbe('FR0308357159'));
		$this->assertFalse(EmbelcotaxIdentifiers::isValidCbe('9123456789'));
		$this->assertTrue(EmbelcotaxIdentifiers::isValidCbe('9123456789', true), 'foreign organisation number');
		$this->assertSame('0308.357.159', EmbelcotaxIdentifiers::formatCbe('308357159'));
	}

	public function testCbeFromVat()
	{
		$this->assertSame('0308357159', EmbelcotaxIdentifiers::cbeFromVat('BE 0308.357.159'));
		$this->assertSame('0308357159', EmbelcotaxIdentifiers::cbeFromVat('be308357159'));
		$this->assertSame('', EmbelcotaxIdentifiers::cbeFromVat('FR83813952082'));
		$this->assertSame('', EmbelcotaxIdentifiers::cbeFromVat('BE0308357158'));
	}

	public function testVatAndTin()
	{
		$this->assertSame('FR83813952082', EmbelcotaxIdentifiers::normalizeVat('fr 83 813 952 082'));
		$this->assertSame('NL123456789B01', EmbelcotaxIdentifiers::normalizeVat('123456789B01', 'NL'));
		$this->assertSame('', EmbelcotaxIdentifiers::normalizeVat('123', ''));
		$this->assertSame('EL094014201', EmbelcotaxIdentifiers::normalizeVat('094014201', 'GR'), 'Greek VAT prefix is EL');
		$this->assertSame('AB12CD', EmbelcotaxIdentifiers::normalizeTin('ab-12 cd'));
	}

	public function testEeaCountries()
	{
		$this->assertTrue(EmbelcotaxIdentifiers::isEeaCountry('fr'));
		$this->assertTrue(EmbelcotaxIdentifiers::isEeaCountry('NO'));
		$this->assertTrue(EmbelcotaxIdentifiers::isEeaCountry('EL'));
		$this->assertFalse(EmbelcotaxIdentifiers::isEeaCountry('GB'));
		$this->assertFalse(EmbelcotaxIdentifiers::isEeaCountry('CH'));
		$this->assertFalse(EmbelcotaxIdentifiers::isEeaCountry('US'));
	}

	public function testPhoneE164()
	{
		$this->assertSame('+32498123456', EmbelcotaxIdentifiers::phoneE164('0498 12 34 56'));
		$this->assertSame('+3224567890', EmbelcotaxIdentifiers::phoneE164('02/456.78.90'));
		$this->assertSame('+33123456789', EmbelcotaxIdentifiers::phoneE164('0033 1 23 45 67 89'));
		$this->assertSame('+33123456789', EmbelcotaxIdentifiers::phoneE164('+33 1 23 45 67 89'));
		$this->assertSame('', EmbelcotaxIdentifiers::phoneE164('12'));
		$this->assertSame('', EmbelcotaxIdentifiers::phoneE164(''));
	}

	public function testCountryCodes()
	{
		$this->assertSame('150', EmbelcotaxCountry::insCode('BE'));
		$this->assertSame('111', EmbelcotaxCountry::insCode('fr'));
		$this->assertSame('103', EmbelcotaxCountry::insCode('DE'));
		$this->assertSame('129', EmbelcotaxCountry::insCode('NL'));
		$this->assertSame('112', EmbelcotaxCountry::insCode('GB'));
		$this->assertSame('402', EmbelcotaxCountry::insCode('US'));
		$this->assertSame('', EmbelcotaxCountry::insCode('ZZ'));
		$this->assertSame('', EmbelcotaxCountry::insCode(''));
		$this->assertSame('999', EmbelcotaxCountry::insCode('ZZ', 'ZZ=999, GB=113'));
		$this->assertSame('113', EmbelcotaxCountry::insCode('GB', 'zz=999;gb=113'));
	}

	public function testCountryTableHasNoDuplicateAndCoversTheEea()
	{
		$map = EmbelcotaxCountry::load();
		$this->assertGreaterThan(200, count($map));
		foreach (EmbelcotaxIdentifiers::EEA_COUNTRIES as $iso) {
			$this->assertArrayHasKey($iso, $map, $iso);
		}
		foreach ($map as $iso => $code) {
			$this->assertMatchesRegularExpression('/^[0-9]{3}$/', $code, $iso);
			$this->assertNotSame('000', $code, $iso);
		}
	}
}
