<?php

namespace App\Services\Trade;

use App\Services\Ledger\Ledger;
use Illuminate\Support\Facades\DB;

class BankReconcile
{
    public function __construct(private Ledger $ledger) {}

    /** Mark journal lines as cleared and store the reconciliation result. */
    public function finish(int $accountId, $statementDate, float $statementBalance, array $clearedLineIds): int
    {
        return DB::transaction(function () use ($accountId, $statementDate, $statementBalance, $clearedLineIds) {
            DB::table('journal_lines')->whereIn('id', $clearedLineIds)->where('account_id', $accountId)->update(['reconciled' => true]);
            $book = $this->ledger->balance($accountId, null, $statementDate);
            $uncleared = (float) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->where('l.account_id', $accountId)->where('l.reconciled', false)->where('e.entry_date', '<=', $statementDate)->sum(DB::raw('l.debit - l.credit'));
            return DB::table('bank_reconciliations')->insertGetId(['business_id' => auth()->user()->business_id, 'account_id' => $accountId,
                'statement_date' => $statementDate, 'statement_balance' => $statementBalance, 'book_balance' => $book,
                'difference' => round($book - $uncleared - $statementBalance, 2), 'created_at' => now(), 'updated_at' => now()]);
        });
    }
}
