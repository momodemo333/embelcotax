<?php

use PHPUnit\Framework\TestCase;

class AggregatorTest extends TestCase
{
	/**
	 * @param int    $socid Third party
	 * @param int    $inv   Invoice id
	 * @param float  $ht    Total excl. VAT
	 * @param float  $ttc   Total incl. VAT
	 * @param bool   $inYear Invoice date in the year
	 * @param string $account Accounting account
	 * @param int[]  $cats  Categories
	 * @param int    $type  Invoice type
	 * @return array<string,mixed>
	 */
	private function line($socid, $inv, $ht, $ttc, $inYear = true, $account = '', $cats = array(), $type = 0)
	{
		return array('socid' => $socid, 'invoice_id' => $inv, 'invoice_ref' => 'SI' . $inv, 'invoice_type' => $type, 'datef' => '2026-03-01', 'in_year' => $inYear,
			'line_id' => mt_rand(1, 99999), 'total_ht' => $ht, 'total_ttc' => $ttc, 'account' => $account, 'categories' => $cats, 'label' => 'x');
	}

	public function testRubricResolutionOrder()
	{
		$agg = new EmbelcotaxAggregator(array('6132' => 'a', '61321' => 'b'), array(7 => 'd'));
		$this->assertSame('b', $agg->rubricOfLine(array('account' => '613210', 'categories' => array(7)), 'c'), 'longest account prefix wins over category');
		$this->assertSame('a', $agg->rubricOfLine(array('account' => '613200'), 'c'));
		$this->assertSame('d', $agg->rubricOfLine(array('account' => '604000', 'categories' => array(3, 7)), 'c'), 'category when no account rule');
		$this->assertSame('c', $agg->rubricOfLine(array('account' => '604000'), 'c'), 'default rubric of the beneficiary');
		$this->assertNull($agg->rubricOfLine(array('account' => '604000'), ''), 'no default rubric');
		$this->assertNull($agg->rubricOfLine(array('account' => '604000'), 'c', true), 'only mapped lines for this beneficiary');
		$strict = new EmbelcotaxAggregator(array('6132' => 'a'), array(), true);
		$this->assertNull($strict->rubricOfLine(array('account' => '604000'), 'b'), 'only mapped lines (global)');
		$this->assertSame('a', $strict->rubricOfLine(array('account' => '613200'), 'b'));
	}

	public function testCreditNotesAreDeductedAndBenefitsAreVatIncluded()
	{
		$agg = new EmbelcotaxAggregator();
		$lines = array(
			$this->line(1, 10, 1000, 1210),
			$this->line(1, 11, -200, -242, true, '', array(), 2),
			$this->line(2, 20, 400, 484),
		);
		$res = $agg->compute(array(1 => array('rubric' => 'b'), 2 => array('rubric' => 'c')), $lines, array(), array());
		$this->assertEqualsWithDelta(800.0, $res[1]['amounts']['b'], 0.001);
		$this->assertEqualsWithDelta(800.0, $res[1]['total'], 0.001);
		$this->assertEqualsWithDelta(484.0, $res[2]['amounts']['c'], 0.001, 'benefits in kind: VAT included');
		$this->assertSame(array(10, 11), $res[1]['invoices']);
	}

	public function testNegativeRubricIsClampedWithAlert()
	{
		$agg = new EmbelcotaxAggregator();
		$res = $agg->compute(array(1 => array('rubric' => 'a')), array($this->line(1, 11, -50, -60.5, true, '', array(), 2)), array(), array());
		$this->assertSame(0.0, $res[1]['amounts']['a']);
		$this->assertContains('NegativeRubric_a', $res[1]['alerts']);
		$this->assertFalse($res[1]['above_threshold']);
	}

	public function testThresholdIs250PerBeneficiary()
	{
		$agg = new EmbelcotaxAggregator();
		$res = $agg->compute(
			array(1 => array('rubric' => 'b'), 2 => array('rubric' => 'b')),
			array($this->line(1, 1, 250, 302.5), $this->line(2, 2, 250.01, 302.51)),
			array(),
			array()
		);
		$this->assertFalse($res[1]['above_threshold'], 'exactly 250 does not exceed the threshold');
		$this->assertTrue($res[2]['above_threshold']);
		$custom = new EmbelcotaxAggregator(array(), array(), false, 0);
		$res = $custom->compute(array(1 => array('rubric' => 'b')), array($this->line(1, 1, 10, 12.1)), array(), array());
		$this->assertTrue($res[1]['above_threshold']);
	}

	public function testPaymentsOfTheYearAreBroughtBackToTheDeclaredBasis()
	{
		$agg = new EmbelcotaxAggregator(array('6132' => 'a'), array(), true);
		$lines = array(
			// Invoice 10 (year): 1000 HT on a mapped account + 500 HT not retained, 21 % VAT => TTC 1815.
			$this->line(1, 10, 1000, 1210, true, '613200'),
			$this->line(1, 10, 500, 605, true, '604000'),
			// Invoice 5 of the previous year, paid this year: 300 HT retained.
			$this->line(1, 5, 300, 363, false, '613200'),
		);
		$invoices = array(10 => array('total_ttc' => 1815), 5 => array('total_ttc' => 363));
		$payments = array(
			array('socid' => 1, 'invoice_id' => 10, 'amount' => 907.5),  // half of invoice 10
			array('socid' => 1, 'invoice_id' => 5, 'amount' => 363),     // invoice 5 fully
		);
		$res = $agg->compute(array(1 => array('rubric' => '')), $lines, $invoices, $payments);
		$this->assertEqualsWithDelta(1000.0, $res[1]['total'], 0.001, 'only the invoice of the year counts in the total');
		$this->assertEqualsWithDelta(500.0 + 300.0, $res[1]['paid'], 0.001, 'paid = 907.5 x 1000/1815 + 363 x 300/363');
	}

	/**
	 * Credit note turned into a discount and used on a paid invoice: the
	 * discount line is not deducted twice and the part of the invoice it
	 * settles is not counted as paid (review B1).
	 */
	public function testDiscountFromCreditNoteOnPaidInvoice()
	{
		$agg = new EmbelcotaxAggregator();
		$discount = $this->line(1, 3, -200, -200);
		$discount['basis_only'] = true;
		$lines = array(
			$this->line(1, 1, 1000, 1000),                                         // invoice A, paid 1000
			$this->line(1, 2, -200, -200, true, '', array(), 2),                   // credit note, converted to a discount
			$this->line(1, 3, 500, 500), $discount,                                // invoice B: 500 - 200 = 300, paid 300
		);
		$invoices = array(1 => array('total_ttc' => 1000), 2 => array('total_ttc' => -200), 3 => array('total_ttc' => 300));
		$payments = array(array('socid' => 1, 'invoice_id' => 1, 'amount' => 1000), array('socid' => 1, 'invoice_id' => 3, 'amount' => 300));
		$res = $agg->compute(array(1 => array('rubric' => 'b')), $lines, $invoices, $payments);
		$this->assertEqualsWithDelta(1300.0, $res[1]['total'], 0.001, '1000 - 200 + 500');
		$this->assertEqualsWithDelta(1300.0, $res[1]['paid'], 0.001, 'money actually paid: 1000 + 300');
	}

	public function testCreditNoteOnPreviousYearIsSignalled()
	{
		$agg = new EmbelcotaxAggregator();
		$cn = $this->line(1, 2, -100, -100, true, '', array(), 2);
		$cn['credits_previous_year'] = true;
		$res = $agg->compute(array(1 => array('rubric' => 'b')), array($this->line(1, 1, 1000, 1000), $cn), array(), array());
		$this->assertContains('CreditNoteOnPreviousYear', $res[1]['alerts']);
		$this->assertEqualsWithDelta(900.0, $res[1]['total'], 0.001);
	}

	/**
	 * E2E finding A1: a subject supplier without default rubric and without
	 * matching rule must not disappear silently.
	 */
	public function testLinesWithoutRubricAreSignalled()
	{
		$agg = new EmbelcotaxAggregator(array('6132' => 'a'));
		$res = $agg->compute(array(1 => array('rubric' => '')), array($this->line(1, 1, 640, 640, true, '604000')), array(), array());
		$this->assertArrayHasKey(1, $res);
		$this->assertContains('LinesWithoutRubric', $res[1]['alerts']);
		$this->assertSame(0.0, $res[1]['total']);
		$this->assertEqualsWithDelta(640.0, $res[1]['unassigned'], 0.001);
		$strict = new EmbelcotaxAggregator(array('6132' => 'a'));
		$res = $strict->compute(array(1 => array('rubric' => '', 'only_mapped' => 1)), array($this->line(1, 1, 640, 640, true, '604000')), array(), array());
		$this->assertSame(array(), $res, 'only mapped lines on purpose: nothing to signal');
	}

	public function testPaymentWithoutInvoiceOfTheYear()
	{
		$agg = new EmbelcotaxAggregator();
		$res = $agg->compute(
			array(1 => array('rubric' => 'b')),
			array($this->line(1, 5, 300, 363, false)),
			array(5 => array('total_ttc' => 363)),
			array(array('socid' => 1, 'invoice_id' => 5, 'amount' => 363))
		);
		$this->assertSame(0.0, $res[1]['total']);
		$this->assertEqualsWithDelta(300.0, $res[1]['paid'], 0.001);
		$this->assertContains('PaidAboveThresholdTotalBelow', $res[1]['alerts']);
	}

	public function testUnknownThirdPartiesAreIgnored()
	{
		$agg = new EmbelcotaxAggregator();
		$res = $agg->compute(array(1 => array('rubric' => 'b')), array($this->line(9, 1, 1000, 1210)), array(), array(array('socid' => 9, 'invoice_id' => 1, 'amount' => 10)));
		$this->assertSame(array(), $res);
	}

	public function testRoundingPerRubric()
	{
		$agg = new EmbelcotaxAggregator();
		$lines = array();
		for ($i = 0; $i < 3; $i++) {
			$lines[] = $this->line(1, 1, 100.333, 121.40293);
		}
		$res = $agg->compute(array(1 => array('rubric' => 'b')), $lines, array(), array());
		$this->assertSame(301.0, $res[1]['amounts']['b']);
		$this->assertSame(301.0, EmbelcotaxAggregator::total(array('b' => 300.999)));
	}
}
