<?php

namespace Tests\Unit;

use App\Services\Trade\EmiCalculator;
use PHPUnit\Framework\TestCase;

class EmiCalculatorTest extends TestCase
{
    public function test_flat_interest_total_and_exact_sums(): void
    {
        $s = EmiCalculator::schedule(12000, 12, 12, 'flat', 1, '2026-01-31');
        $this->assertSame(1440.0, $s['interest']);
        $this->assertSame(13440.0, $s['total']);
        $this->assertSame('2026-02-28', $s['rows'][1]['due_date']);      // month-end safe
        $this->assertEqualsWithDelta(12000, array_sum(array_column($s['rows'], 'principal')), 0.001);
    }

    public function test_reducing_balance_ends_at_zero(): void
    {
        $s = EmiCalculator::schedule(12000, 12, 12, 'reducing', 1, '2026-01-01');
        $this->assertSame(794.23, $s['interest']);
        $this->assertEqualsWithDelta(12000, $s['principal'], 0.001);
    }

    public function test_zero_rate_has_no_interest(): void
    {
        $s = EmiCalculator::schedule(1000, 3, 0, 'reducing', 1, '2026-12-01');
        $this->assertSame(0.0, $s['interest']);
        $this->assertSame(1000.0, $s['total']);
    }

    public function test_rejects_bad_input(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EmiCalculator::schedule(0, 6, 10, 'flat', 1, '2026-01-01');
    }
}
