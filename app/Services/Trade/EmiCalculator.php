<?php

namespace App\Services\Trade;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Pure schedule maths (no database), so it can be unit-tested on its own.
 *  flat     : interest = principal * annual% * (periods * interval_months / 12), split equally
 *  reducing : equal installments (EMI formula) on the declining balance
 * Returns rows: no, due_date, principal, interest, amount - the last row absorbs rounding so sums are exact.
 */
final class EmiCalculator
{
    /** @return array{rows: array<int,array>, principal: float, interest: float, total: float} */
    public static function schedule(float $principal, int $periods, float $annualRate, string $type, int $intervalMonths, string $firstDue): array
    {
        if ($principal <= 0 || $periods < 1 || $periods > 120 || $annualRate < 0 || $intervalMonths < 1 || $intervalMonths > 12) {
            throw new InvalidArgumentException('Invalid EMI inputs.');
        }
        if (!in_array($type, ['flat', 'reducing'], true)) {
            throw new InvalidArgumentException('EMI type must be flat or reducing.');
        }
        $first = new DateTimeImmutable($firstDue);
        $rows = [];
        $balance = $principal;
        $periodRate = $annualRate / 100 * $intervalMonths / 12;

        if ($type === 'flat') {
            $totalInterest = round($principal * $periodRate * $periods, 2);
        } else {
            $emi = $periodRate > 0 ? $principal * $periodRate / (1 - pow(1 + $periodRate, -$periods)) : $principal / $periods;
        }

        $sumP = $sumI = 0.0;
        for ($n = 1; $n <= $periods; $n++) {
            $last = $n === $periods;
            if ($type === 'flat') {
                $p = $last ? round($principal - $sumP, 2) : round($principal / $periods, 2);
                $i = $last ? round($totalInterest - $sumI, 2) : round($totalInterest / $periods, 2);
            } else {
                $i = $last ? round($balance * $periodRate, 2) : round($balance * $periodRate, 2);
                $p = $last ? round($balance, 2) : round($emi - $i, 2);
            }
            $balance = round($balance - $p, 2);
            $sumP += $p;
            $sumI += $i;
            $rows[] = ['no' => $n, 'due_date' => self::addMonths($first, ($n - 1) * $intervalMonths), 'principal' => $p, 'interest' => $i, 'amount' => round($p + $i, 2)];
        }
        return ['rows' => $rows, 'principal' => round($sumP, 2), 'interest' => round($sumI, 2), 'total' => round($sumP + $sumI, 2)];
    }

    /** Month arithmetic that never overflows (31 Jan + 1 month = 28/29 Feb). */
    private static function addMonths(DateTimeImmutable $d, int $m): string
    {
        $y = (int) $d->format('Y');
        $mo = (int) $d->format('n') - 1 + $m;
        $y += intdiv($mo, 12);
        $mo = $mo % 12 + 1;
        $day = min((int) $d->format('j'), (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $mo)))->format('t'));
        return sprintf('%04d-%02d-%02d', $y, $mo, $day);
    }
}
