<?php

namespace App\Services\Ledger;

use App\Models\JournalEntry;
use App\Services\Trade\Audit;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Manual vouchers - all land in the same journal tables as automatic postings.
 *  payment  : Dr expense/other account   Cr cash/bank
 *  receipt  : Dr cash/bank               Cr income/other account
 *  contra   : Dr cash/bank (to)          Cr cash/bank (from)
 *  journal  : free balanced lines
 *  opening  : balanced opening balances (use opening_balance_equity as the counter account)
 */
class VoucherDesk
{
    public function __construct(private Ledger $ledger) {}

    public function payment(int $cashAcc, int $toAcc, float $amt, $date, ?string $note = null, ?array $party = null): JournalEntry
    {
        return $this->one('payment', [['account' => $toAcc, 'dr' => $amt, 'party' => $party], ['account' => $cashAcc, 'cr' => $amt]], $date, $note);
    }

    public function receipt(int $cashAcc, int $fromAcc, float $amt, $date, ?string $note = null, ?array $party = null): JournalEntry
    {
        return $this->one('receipt', [['account' => $cashAcc, 'dr' => $amt], ['account' => $fromAcc, 'cr' => $amt, 'party' => $party]], $date, $note);
    }

    public function contra(int $from, int $to, float $amt, $date, ?string $note = null): JournalEntry
    {
        if ($from === $to) {
            throw new DomainException('Contra needs two different accounts.');
        }
        return $this->one('contra', [['account' => $to, 'dr' => $amt], ['account' => $from, 'cr' => $amt]], $date, $note);
    }

    public function journal(array $lines, $date, ?string $note = null, string $kind = 'journal'): JournalEntry
    {
        return $this->one($kind, $lines, $date, $note);
    }

    public function reverse(JournalEntry $e, string $reason): void
    {
        DB::transaction(function () use ($e, $reason) {
            if ($e->source_type !== 'voucher') {
                throw new DomainException('Reverse the originating document (sale, purchase...) instead of its journal.');
            }
            $this->ledger->reverseSource('voucher', $e->source_id, $reason);
            Audit::log('reverse', 'voucher', $e->id, null, ['reason' => $reason]);
        });
    }

    private function one(string $kind, array $lines, $date, ?string $note): JournalEntry
    {
        return DB::transaction(function () use ($kind, $lines, $date, $note) {
            $id = (int) DB::table('settings')->where('business_id', auth()->user()->business_id)->where('key', 'seq.voucher')->lockForUpdate()->value('value') + 1;
            DB::table('settings')->updateOrInsert(['business_id' => auth()->user()->business_id, 'key' => 'seq.voucher'], ['value' => (string) $id]);
            $e = $this->ledger->post('voucher', $id, 'main', $date, $lines, ['kind' => $kind, 'narration' => $note])
                ?? throw new DomainException('Voucher has no amount.');
            Audit::log('post', 'voucher', $e->id, null, ['kind' => $kind, 'total' => $e->total]);
            return $e;
        });
    }
}
