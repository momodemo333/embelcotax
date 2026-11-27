<?php

use PHPUnit\Framework\TestCase;

class CheckerTest extends TestCase
{
	/**
	 * @param array<int,array{code:string,level:string}> $anomalies Anomalies
	 * @return string[]
	 */
	private function codes(array $anomalies)
	{
		return array_map(function ($a) {
			return $a['code'];
		}, $anomalies);
	}

	public function testDebtor()
	{
		$ok = array('kind' => 'organisation', 'name' => 'X', 'cbe' => '0308357159', 'street' => 'Rue 1', 'zip' => '1000', 'town' => 'Bxl', 'country_iso' => 'BE');
		$this->assertSame(array(), EmbelcotaxChecker::checkDebtor($ok));
		$this->assertContains('DebtorCbeMissing', $this->codes(EmbelcotaxChecker::checkDebtor(array_merge($ok, array('cbe' => '')))));
		$this->assertContains('InvalidCbe', $this->codes(EmbelcotaxChecker::checkDebtor(array_merge($ok, array('cbe' => '0308357158')))));
		$this->assertContains('DebtorAddressIncomplete', $this->codes(EmbelcotaxChecker::checkDebtor(array_merge($ok, array('town' => '')))));
		$person = array('kind' => 'person', 'lastname' => 'Doe', 'ssin' => '', 'street' => 'Rue 1', 'zip' => '1000', 'town' => 'Bxl', 'country_iso' => 'BE');
		$this->assertContains('DebtorSsinMissing', $this->codes(EmbelcotaxChecker::checkDebtor($person)));
	}

	public function testContact()
	{
		$this->assertSame(array(), EmbelcotaxChecker::checkContact(array('email' => 'a@b.be', 'lang' => 'nl')));
		$this->assertSame(array('ContactEmailMissing', 'ContactLangInvalid'), $this->codes(EmbelcotaxChecker::checkContact(array('email' => 'x', 'lang' => 'en'))));
		$this->assertSame(array('ContactPhoneInvalid'), $this->codes(EmbelcotaxChecker::checkContact(array('email' => 'a@b.be', 'lang' => 'fr', 'phone_mobile' => '12'))));
	}

	public function testBeneficiaryPerson()
	{
		$p = array('kind' => 'person', 'firstname' => 'Jean', 'lastname' => 'Dewit', 'ssin' => '99090999997', 'country_iso' => 'BE', 'street' => 'K 1', 'zip' => '9000', 'town' => 'Gent', 'profession' => 'Avocat');
		$this->assertSame(array(), EmbelcotaxChecker::checkBeneficiary($p, array('b' => 1000)));
		$noId = array_merge($p, array('ssin' => '', 'street' => ''));
		$c = EmbelcotaxChecker::checkBeneficiary($noId);
		$this->assertContains('PersonIdentificationMissing', $this->codes($c));
		$this->assertTrue(EmbelcotaxChecker::hasBlocking($c));
		$addrOnly = array_merge($p, array('ssin' => ''));
		$c = EmbelcotaxChecker::checkBeneficiary($addrOnly);
		$this->assertSame(array('SsinRecommended'), $this->codes($c), 'name + address are enough, national number recommended');
		$this->assertFalse(EmbelcotaxChecker::hasBlocking($c));
		$this->assertContains('InvalidSsin', $this->codes(EmbelcotaxChecker::checkBeneficiary(array_merge($p, array('ssin' => '99090999998')))));
		$this->assertContains('TinEqualsSsin', $this->codes(EmbelcotaxChecker::checkBeneficiary(array_merge($p, array('tin' => '99090999997')))));
		$this->assertContains('ProfessionMissing', $this->codes(EmbelcotaxChecker::checkBeneficiary(array_merge($p, array('profession' => '')), array('b' => 10))));
	}

	public function testBeneficiaryOrganisation()
	{
		$o = array('kind' => 'organisation', 'name' => 'ACME', 'cbe' => '0308357159', 'country_iso' => 'BE', 'street' => 'R 1', 'zip' => '1000', 'town' => 'Bxl');
		$this->assertSame(array(), EmbelcotaxChecker::checkBeneficiary($o, array('a' => 1000)));
		$this->assertContains('BelgianOrganisationCbeMissing', $this->codes(EmbelcotaxChecker::checkBeneficiary(array_merge($o, array('cbe' => '')))));
		$foreign = array('kind' => 'organisation', 'name' => 'Ltd', 'country_iso' => 'GB', 'street' => '1 High St', 'zip' => 'SW1', 'town' => 'London');
		$this->assertSame(array(), EmbelcotaxChecker::checkBeneficiary($foreign), 'foreign organisation: address is enough');
		$this->assertContains('OrganisationIdentificationMissing', $this->codes(EmbelcotaxChecker::checkBeneficiary(array_merge($foreign, array('town' => '')))));
		$this->assertContains('UnknownCountryCode', $this->codes(EmbelcotaxChecker::checkBeneficiary(array_merge($foreign, array('country_iso' => 'AQ')))));
		$noCountry = EmbelcotaxChecker::checkBeneficiary(array_merge($o, array('country_iso' => '')));
		$this->assertContains('UnknownCountryCode', $this->codes($noCountry), 'address without country');
		$this->assertTrue(EmbelcotaxChecker::hasBlocking($noCountry));
		$this->assertContains('FeesToCompany', $this->codes(EmbelcotaxChecker::checkBeneficiary($o, array('b' => 100))));
		$this->assertContains('BenefitNatureMissing', $this->codes(EmbelcotaxChecker::checkBeneficiary($o, array('c' => 100))));
		$this->assertContains('KindMissing', $this->codes(EmbelcotaxChecker::checkBeneficiary(array_merge($o, array('kind' => '')))));
	}
}
