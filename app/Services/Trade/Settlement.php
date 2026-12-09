<?php

namespace App\Services\Trade;

use App\Models\Advance;
use App\Models\DocPayment;
use DomainException;

/**
 * Money side shared by purchases and sales: split payments, advance consumption and
 * the balance_due recalculation. Journal posting for these lives in the desks that call it.
 */
class Settlement
{
    /** Validate payment rows: [['account'=>id,'method'=>'cash','amount'=>n,'reference'=>?]] */
    public function sumPayments(array $rows): float
    {
        $sum = 0;
        foreach ($rows as $r) {
            if (($r['amount'] ?? 0) < 0 || (($r['amount'] ?? 0) > 0 && empty($r['account']))) {
                throw new DomainException('Each payment needs an account and a positive amount.');
            }
            $sum += (float) $r['amount'];
        }
        return round($sum, 2);
    }

    /** Pick open advances oldest-first until $need is covered. Returns [[advance, take], ...] (locks rows). */
    public function allocateAdvance(string $partyType, int $partyId, float $need): array
    {
        $picked = [];
        $advances = Advance::where('party_type', $partyType)->where('party_id', $partyId)->where('status', 'open')
            ->orderBy('paid_on')->orderBy('id')->lockForUpdate()->get();
        foreach ($advances as $a) {
            if ($need <= 0) {
                break;
            }
            $free = round($a->amount - $a->used - $a->refunded, 2);
            $take = min($free, $need);
            if ($take > 0) {
                $picked[] = [$a, $take];
                $need = round($need - $take, 2);
            }
        }
        if ($need > 0.009) {
            throw new DomainException('Advance balance is not enough for the requested adjustment.');
        }
        return $picked;
    }

    public function advanceBalance(string $partyType, int $partyId): float
    {
        return (float) Advance::where('party_type', $partyType)->where('party_id', $partyId)->where('status', 'open')
            ->selectRaw('COALESCE(SUM(amount - used - refunded),0) as bal')->value('bal');
    }

    public function refresh($doc, string $docType): void
    {
        $paid = (float) DocPayment::where('doc_type', $docType)->where('doc_id', $doc->id)->whereNull('voided_at')->sum('amount');
        $adv = (float) \App\Models\AdvanceApplicationView::forTarget($docType, $doc->id);
        $doc->settled = round($paid + $adv, 2);
        $doc->balance_due = max(round($doc->net_total - $doc->returned - $doc->settled, 2), 0);
        $doc->save();
    }
}
