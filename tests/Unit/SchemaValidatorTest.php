<?php

use PHPUnit\Framework\TestCase;

class SchemaValidatorTest extends TestCase
{
	/** @var EmbelcotaxSchemaValidator */
	private $v;

	protected function setUp(): void
	{
		$this->v = new EmbelcotaxSchemaValidator(EMBELCOTAX_MODULE_DIR . '/schemas/2026');
	}

	/**
	 * The 281.50 forms and the resources of the official FPS example file are valid.
	 */
	public function testOfficialExampleDocumentsAreValid()
	{
		$docs = EmbelcotaxJsonl::decode((string) file_get_contents(EMBELCOTAX_MODULE_DIR . '/tests/Fixtures/exampleBelcotax2026.jsonl'));
		$checked = 0;
		foreach ($docs as $line => $doc) {
			$s = EmbelcotaxSchemaValidator::baseId($doc['$s'] ?? '');
			if (!$this->v->hasSchema($s)) {
				continue; // other form types are not shipped
			}
			$this->assertSame(array(), $this->v->validateDocument($doc), 'line ' . $line);
			$checked++;
		}
		$this->assertGreaterThan(5, $checked);
	}

	/**
	 * The official "format errors" example is rejected on the 281.50-related lines.
	 */
	public function testOfficialFormatErrorExampleIsRejected()
	{
		// The error of the official example is on a 281.10 form ("2076": "100.0", a
		// string instead of a number): its schema is loaded from the test fixtures.
		$v = new EmbelcotaxSchemaValidator(array(EMBELCOTAX_MODULE_DIR . '/schemas/2026', EMBELCOTAX_MODULE_DIR . '/tests/Fixtures/schemas-281.10'));
		$problems = $v->validateFile((string) file_get_contents(EMBELCOTAX_MODULE_DIR . '/tests/Fixtures/example_with_format_errors.jsonl'));
		$this->assertCount(1, $problems);
		$this->assertSame(4, $problems[0]['line'], 'same line as the official feedback');
		$this->assertContains('2076: must be of type number', $problems[0]['errors']);
	}

	public function testTypicalFormatErrors()
	{
		$base = array('$s' => 'urn:f:d:2026:50:2', 'k' => 'K1', 'd' => 'D', 'b' => 'B', 'c' => 'C', '2061' => 100.0);
		$this->assertSame(array(), $this->v->validateDocument($base));
		$this->assertNotEmpty($this->v->validateDocument(array_replace($base, array('2061' => '100.0'))), 'amount as string');
		$this->assertNotEmpty($this->v->validateDocument(array_replace($base, array('2061' => -1.0))), 'negative');
		$this->assertNotEmpty($this->v->validateDocument(array_replace($base, array('2061' => 1.005))), 'more than 2 decimals');
		$this->assertNotEmpty($this->v->validateDocument(array_replace($base, array('9999' => 1.0))), 'unknown zone');
		$this->assertNotEmpty($this->v->validateDocument(array_replace($base, array('2064' => 100.0))), 'read-only zone');
		$this->assertNotEmpty($this->v->validateDocument(array_replace($base, array('2031' => '2'))));
		$missing = $base;
		unset($missing['b']);
		$this->assertContains('b: required', $this->v->validateDocument($missing));
		$this->assertSame(array(), $this->v->validateDocument(array_replace($base, array('$s' => 'urn:f:d:2026:50:2:nl'))), 'language suffix');
		$this->assertNotEmpty($this->v->validateDocument(array_replace($base, array('$s' => 'urn:f:d:2025:50:2'))), 'other year: unknown schema');
	}

	public function testResourceFormats()
	{
		$org = array('$s' => 'urn:r:d:o:1', 'k' => 'O', 'n' => array('fr' => 'X'), 'i' => array('cbein' => '0308.357.159'));
		$this->assertNotEmpty($this->v->validateDocument($org), 'BCE with dots');
		$org['i']['cbein'] = '0308357159';
		$this->assertSame(array(), $this->v->validateDocument($org));
		$org['a'] = array('s' => 'Rue');
		$this->assertContains('a.l: required', $this->v->validateDocument($org), 'country is required in an address');
		$org['a']['l'] = 'BE';
		$this->assertNotEmpty($this->v->validateDocument($org), 'country must be the 3-digit code');
		$org['i'] = array();
		$org['a']['l'] = '150';
		$this->assertNotEmpty($this->v->validateDocument($org), 'empty identification object');
		$person = array('$s' => 'urn:r:d:p:1', 'k' => 'P', 'fn' => 'Jean');
		$this->assertNotEmpty($this->v->validateDocument($person), 'first names are an array');
		$contact = array('$s' => 'urn:r:d:c:1', 'k' => 'C', 'e' => 'a@b.be', 'l' => 'en');
		$this->assertNotEmpty($this->v->validateDocument($contact), 'language fr/nl/de only');
	}

	public function testFileLevelRules()
	{
		$lines = array(
			array('$s' => 'urn:r:d:c:1', 'k' => 'C', 'e' => 'a@b.be', 'l' => 'fr'),
			array('$s' => 'urn:r:d:o:1', 'k' => 'D', 'n' => array('fr' => 'X')),
			array('$s' => 'urn:f:d:2026:50:2', 'k' => 'F1', 'd' => 'D', 'b' => 'MISSING', 'c' => 'C', '2061' => 10.0),
			array('$s' => 'urn:f:d:2026:50:2', 'k' => 'F1', 'd' => 'C', 'b' => 'D', 'c' => 'C', '2061' => 10.0),
			array('$s' => 'urn:f:d:2026:50:2', 'k' => 'F3', 'd' => 'D', 'b' => 'D', 'c' => 'C', '2061' => 10.0, '2031' => '1'),
		);
		$problems = $this->v->validateFile(EmbelcotaxJsonl::encode($lines) . "not json\n");
		$all = json_encode($problems);
		$this->assertStringContainsString('MISSING', $all);
		$this->assertStringContainsString('duplicate key', $all);
		$this->assertStringContainsString('wrong type', $all);
		$this->assertStringContainsString('2031 (nil) requires 2065 = 0', $all);
		$this->assertStringContainsString('invalid JSON', $all);
	}
}
