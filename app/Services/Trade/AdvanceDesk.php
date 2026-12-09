<?php

namespace App\Services\Trade;

use App\Enums\MapKey;
use App\Models\Advance;
use App\Services\Ledger\AccountResolver;
use App\Services\Ledger\Ledger;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Customer advance  = liability  (Dr Cash/Bank, Cr Customer Advances)
 * Supplier advance  = asset      (Dr Supplier Advances, Cr Cash/Bank)
 */
class AdvanceDesk
{
    public function __construct(private Ledger $ledger, private AccountResolver $map) {}

    private function advAccount(string $partyType): int
    {
        return $this->map->for($partyType === 'customer' ? MapKey::CustomerAdvance : MapKey::SupplierAdvance);
    }

    public function receive(string $partyType, int $partyId, float $amount, int $cashAccountId, string $method, $date, ?string $note = null): Advance
    {
        if ($amount <= 0) {
            throw new DomainException('Advance amount must be positive.');
        }
        return DB::transaction(function () use ($partyType, $partyId, $amount, $cashAccountId, $method, $date, $note) {
            $adv = Advance::create([
                'branch_id' => auth()->user()?->branch_id, 'party_type' => $partyType, 'party_id' => $partyId,
                'receipt_no' => Numbering::next($partyType === 'customer' ? 'CADV' : 'SADV', 'advances', 'receipt_no'),
                'paid_on' => $date, 'cash_account_id' => $cashAccountId, 'method' => $method, 'amount' => $amount, 'note' => $note,
                'created_by' => auth()->id(),
            ]);
            $party = [$partyType, $partyId];
            $lines = $partyType === 'customer'
                ? [['account' => $cashAccountId, 'dr' => $amount], ['account' => $this->advAccount('customer'), 'cr' => $amount, 'party' => $party]]
                : [['account' => $this->advAccount('supplier'), 'dr' => $amount, 'party' => $party], ['account' => $cashAccountId, 'cr' => $amount]];
            $this->ledger->post('advance', $adv->id, 'receive', $date, $lines,
                ['kind' => $partyType === 'customer' ? 'receipt' : 'payment', 'narration' => "Advance {$adv->receipt_no}"]);
            Audit::log('payment', 'advance', $adv->id, null, $adv->toArray());
            return $adv;
        });
    }

    /** Consume advances against a sale/purchase. Posts: customer Dr Advances Cr Receivable | supplier Dr Payable Cr Advances. */
    public function applyTo(string $targetType, $doc, string $partyType, int $partyId, float $amount, $date): float
    {
        if ($amount <= 0) {
            return 0;
        }
        $settle = app(Settlement::class);
        foreach ($settle->allocateAdvance($partyType, $partyId, $amount) as [$adv, $take]) {
            $adv->used = round($adv->used + $take, 2);
            $adv->status = round($adv->amount - $adv->used - $adv->refunded, 2) <= 0 ? 'exhausted' : 'open';
            $adv->save();
            DB::table('advance_applications')->insert(['advance_id' => $adv->id, 'target_type' => $targetType, 'target_id' => $doc->id,
                'amount' => $take, 'created_at' => now(), 'updated_at' => now()]);
        }
        $party = [$partyType, $partyId];
        $lines = $partyType === 'customer'
            ? [['account' => $this->advAccount('customer'), 'dr' => $amount, 'party' => $party],
               ['account' => $this->map->for(MapKey::Receivable), 'cr' => $amount, 'party' => $party]]
            : [['account' => $this->map->for(MapKey::Payable), 'dr' => $amount, 'party' => $party],
               ['account' => $this->advAccount('supplier'), 'cr' => $amount, 'party' => $party]];
        $this->ledger->post($targetType, $doc->id, 'advance', $date, $lines, ['narration' => "Advance adjusted to {$doc->doc_no}"]);
        return $amount;
    }

    /** Undo advance consumption of a document (used on cancel / edit). */
    public function releaseFrom(string $targetType, int $docId): void
    {
        $rows = DB::table('advance_applications')->where('target_type', $targetType)->where('target_id', $docId)->whereNull('voided_at')->get();
        foreach ($rows as $r) {
            $adv = Advance::lockForUpdate()->find($r->advance_id);
            $adv->used = round($adv->used - $r->amount, 2);
            $adv->status = 'open';
            $adv->save();
            DB::table('advance_applications')->where('id', $r->id)->update(['voided_at' => now()]);
        }
    }

    /** Return unused advance to the party in cash/bank. */
    public function refund(Advance $adv, float $amount, int $cashAccountId, $date): void
    {
        DB::transaction(function () use ($adv, $amount, $cashAccountId, $date) {
            $adv = Advance::lockForUpdate()->findOrFail($adv->id);
            $free = round($adv->amount - $adv->used - $adv->refunded, 2);
            if ($amount <= 0 || $amount > $free) {
                throw new DomainException("Refund exceeds unused advance ({$free}).");
            }
            $adv->refunded = round($adv->refunded + $amount, 2);
            $adv->status = round($free - $amount, 2) <= 0 ? 'exhausted' : 'open';
            $adv->save();
            $app = DB::table('advance_applications')->insertGetId(['advance_id' => $adv->id, 'target_type' => 'refund', 'target_id' => null,
                'amount' => $amount, 'created_at' => now(), 'updated_at' => now()]);
            $party = [$adv->party_type, $adv->party_id];
            $lines = $adv->party_type === 'customer'
                ? [['account' => $this->advAccount('customer'), 'dr' => $amount, 'party' => $party], ['account' => $cashAccountId, 'cr' => $amount]]
                : [['account' => $cashAccountId, 'dr' => $amount], ['account' => $this->advAccount('supplier'), 'cr' => $amount, 'party' => $party]];
            $this->ledger->post('advance', $adv->id, "refund:{$app}", $date, $lines, ['kind' => 'payment', 'narration' => "Advance refund {$adv->receipt_no}"]);
            Audit::log('refund', 'advance', $adv->id, null, ['amount' => $amount]);
        });
    }
}
