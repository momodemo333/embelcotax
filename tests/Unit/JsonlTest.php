<?php

use PHPUnit\Framework\TestCase;

class JsonlTest extends TestCase
{
	/** @var EmbelcotaxSchemaValidator */
	private $validator;

	protected function setUp(): void
	{
		$this->validator = new EmbelcotaxSchemaValidator(EMBELCOTAX_MODULE_DIR . '/schemas/2026');
	}

	/**
	 * @return array<int,array<string,mixed>> Documents of a complete file
	 */
	private function buildFile(array $ficheOverrides = array())
	{
		$j = new EmbelcotaxJsonl('EBT-0308357159', 2026);
		$docs = array();
		$docs[] = $j->contactDocument(array('firstname' => 'Anne', 'lastname' => 'Dupont', 'email' => 'anne@example.com', 'lang' => 'fr', 'phone_fixed' => '02 456 78 90'));
		$docs[] = $j->entityDocument($j->debtorKey(), array('kind' => 'organisation', 'name' => 'Ma Société SRL', 'cbe' => '0308.357.159', 'street' => 'Rue Principale 15', 'zip' => '1000', 'town' => 'Bruxelles', 'country_iso' => 'BE'));
		$docs[] = $j->entityDocument($j->beneficiaryKey(12), array('kind' => 'person', 'firstname' => 'Jean', 'lastname' => 'Dewit', 'ssin' => '99.09.09-999.97', 'cbe' => '0503832450', 'street' => 'Kerkstraat 1', 'zip' => '9000', 'town' => 'Gent', 'country_iso' => 'BE'));
		$docs[] = $j->entityDocument($j->beneficiaryKey(13), array('kind' => 'organisation', 'name' => 'Conseil SAS', 'vat' => 'FR83813952082', 'street' => '1 rue de Rivoli', 'zip' => '75004', 'town' => 'Paris', 'country_iso' => 'FR'));
		$docs[] = $j->ficheDocument(array_merge(array('socid' => 12, 'seq' => 1, 'amounts' => array('b' => 1500.5, 'd' => 49.5), 'paid' => 1000, 'profession' => 'Avocat'), $ficheOverrides));
		$docs[] = $j->ficheDocument(array('socid' => 13, 'seq' => 2, 'amounts' => array('a' => 800, 'c' => 121.0), 'paid' => 921, 'nature_c' => 'Voyage'));
		return $docs;
	}

	public function testKeysAreStableAndPrefixed()
	{
		$j = new EmbelcotaxJsonl('EBT 0308/357159', 2026);
		$this->assertSame('EBT0308357159-2026-C', $j->contactKey());
		$this->assertSame('EBT0308357159-2026-D', $j->debtorKey());
		$this->assertSame('EBT0308357159-2026-B42', $j->beneficiaryKey(42));
		$this->assertSame('EBT0308357159-2026-F50-42', $j->ficheKey(42));
		$this->assertSame('urn:f:d:2026:50:2', $j->getFicheSchema());
		$j2 = new EmbelcotaxJsonl('X', 2027, 'urn:f:d:{YEAR}:50:3');
		$this->assertSame('urn:f:d:2027:50:3', $j2->getFicheSchema());
	}

	public function testFicheZones()
	{
		$docs = $this->buildFile();
		$f = $docs[4];
		$this->assertSame('urn:f:d:2026:50:2', $f['$s']);
		$this->assertSame('EBT-0308357159-2026-F50-12', $f['k']);
		$this->assertSame('EBT-0308357159-2026-D', $f['d']);
		$this->assertSame('EBT-0308357159-2026-B12', $f['b']);
		$this->assertSame('EBT-0308357159-2026-C', $f['c']);
		$this->assertSame('1', $f['2010']);
		$this->assertSame(1500.5, $f['2061']);
		$this->assertSame(49.5, $f['2063']);
		$this->assertArrayNotHasKey('2060', $f, 'empty zones are omitted');
		$this->assertArrayNotHasKey('2064', $f, 'total is computed by the FPS (read-only)');
		$this->assertSame(1000.0, $f['2065']);
		$this->assertArrayNotHasKey('2031', $f);
		$this->assertSame('Avocat', $f['2107']);
		$this->assertSame('Voyage', $docs[5]['2103']);
		$this->assertArrayNotHasKey('2065', $docs[5], 'paid = total: zone g is omitted');
	}

	public function testNilWhenNothingPaid()
	{
		$f = $this->buildFile(array('paid' => 0))[4];
		$this->assertSame(0.0, $f['2065']);
		$this->assertSame('1', $f['2031']);
		$this->assertSame(array(), EmbelcotaxSchemaValidator::businessRules($f));
	}

	public function testReplaceFlag()
	{
		$f = $this->buildFile(array('replace' => true))[4];
		$this->assertSame('3', $f['2205']);
	}

	public function testResources()
	{
		$docs = $this->buildFile();
		$this->assertSame(array('fn' => array('Anne'), 'ln' => array('Dupont'), 'e' => 'anne@example.com', 'p' => array('l' => '+3224567890'), 'l' => 'fr'), array_diff_key($docs[0], array('$s' => 1, 'k' => 1)));
		$this->assertSame(array('cbein' => '0308357159'), $docs[1]['i']);
		$this->assertSame(array('fr' => 'Ma Société SRL'), $docs[1]['n']);
		$this->assertSame('150', $docs[1]['a']['l']);
		$this->assertSame('urn:r:d:p:1', $docs[2]['$s']);
		$this->assertSame(array('ssin' => '99090999997', 'cbein' => '0503832450'), $docs[2]['i']);
		$this->assertSame(array('Jean'), $docs[2]['fn']);
		$this->assertSame(array('vat' => 'FR83813952082'), $docs[3]['i']);
		$this->assertSame('111', $docs[3]['a']['l']);
	}

	public function testEncodedAmountsAreJsonNumbers()
	{
		$content = EmbelcotaxJsonl::encode($this->buildFile());
		$lines = explode("\n", rtrim($content, "\n"));
		$this->assertCount(6, $lines);
		$this->assertStringContainsString('"2061":1500.5', $lines[4]);
		$this->assertStringContainsString('"2065":1000.0', $lines[4]);
		$this->assertStringContainsString('"2060":800.0', $lines[5]);
		$this->assertStringNotContainsString('"2061":"', $content);
		$this->assertSame(0, preg_match('/\r/', $content));
		$decoded = EmbelcotaxJsonl::decode($content);
		$this->assertSame(1500.5, $decoded[5]['2061']);
	}

	public function testGeneratedFileIsValidAgainstOfficialSchemas()
	{
		$content = EmbelcotaxJsonl::encode($this->buildFile());
		$this->assertSame(array(), $this->validator->validateFile($content));
		foreach ($this->buildFile() as $doc) {
			$this->assertSame(array(), $this->validator->validateDocument($doc), json_encode($doc));
		}
	}

	public function testDeleteDocument()
	{
		$d = EmbelcotaxJsonl::deleteFicheDocument('EBT-1-2026-F50-3');
		$this->assertSame(array(), $this->validator->validateDocument($d));
		$this->assertSame('{"$s":"urn:f:x:1","k":"EBT-1-2026-F50-3"}' . "\n", EmbelcotaxJsonl::encode(array($d)));
	}

	public function testLongValuesAreCut()
	{
		$j = new EmbelcotaxJsonl('P', 2026);
		$doc = $j->entityDocument('P-B1', array('kind' => 'person', 'lastname' => str_repeat('é', 80), 'street' => str_repeat('a', 150), 'zip' => '1000', 'town' => 'X', 'country_iso' => 'BE'));
		$this->assertSame(50, mb_strlen($doc['ln'][0], 'UTF-8'));
		$this->assertSame(100, strlen($doc['a']['s']));
		$this->assertSame(array(), $this->validator->validateDocument($doc));
	}
}
