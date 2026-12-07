<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 */

use PHPUnit\Framework\TestCase;

/**
 * A CSV cell must never be read as a formula by a spreadsheet.
 *
 * @covers EmbelcotaxExport
 */
class CsvCellTest extends TestCase
{
	public static function setUpBeforeClass(): void
	{
		require_once EMBELCOTAX_MODULE_DIR . '/class/embelcotaxexport.class.php';
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function cells(): array
	{
		return array(
			'text' => array('Dupont SRL', 'Dupont SRL'),
			'empty' => array('', ''),
			'negative number' => array('-12.50', '-12.50'),
			'equal' => array('=1+1', "'=1+1"),
			'plus' => array('+cmd|x', "'+cmd|x"),
			'minus' => array('-cmd|x', "'-cmd|x"),
			'at' => array('@SUM(A1)', "'@SUM(A1)"),
			'tab' => array("\t=1+1", "'\t=1+1"),
			'carriage return' => array("\r=1+1", "'\r=1+1"),
			'line feed' => array("\n=1+1", "'\n=1+1"),
			'tab then number' => array("\t12", "'\t12"),
		);
	}

	/**
	 * @dataProvider cells
	 * @param string $in       Value
	 * @param string $expected Cell
	 * @return void
	 */
	public function testCsvCell(string $in, string $expected): void
	{
		$this->assertSame($expected, EmbelcotaxExport::csvCell($in));
	}
}
