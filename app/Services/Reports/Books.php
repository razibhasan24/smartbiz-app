<?php

namespace App\Services\Reports;

use App\Support\BusinessContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Every financial report is computed from journal_lines only, so it always reproduces from the ledger. */
class Books
{
    private function base()
    {
        return DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')->where('e.business_id', BusinessContext::requireBusinessId());
    }

    public function trialBalance($asOf = null): array
    {
        $rows = $this->base()->when($asOf, fn ($q) => $q->where('e.entry_date', '<=', $asOf))
            ->groupBy('a.id', 'a.name', 'a.type')->select('a.id', 'a.name', 'a.type', DB::raw('SUM(l.debit) d'), DB::raw('SUM(l.credit) c'))
            ->orderBy('a.type')->orderBy('a.name')->get()->map(function ($r) {
                $net = round($r->d - $r->c, 2);
                return ['account' => $r->name, 'type' => $r->type, 'debit' => $net > 0 ? $net : 0, 'credit' => $net < 0 ? -$net : 0];
            });
        return ['rows' => $rows, 'debit' => round($rows->sum('debit'), 2), 'credit' => round($rows->sum('credit'), 2)];
    }

    public function incomeStatement($from, $to): array
    {
        $rows = $this->base()->whereBetween('e.entry_date', [$from, $to])->whereIn('a.type', ['income', 'expense'])
            ->groupBy('a.id', 'a.name', 'a.type')->select('a.name', 'a.type', DB::raw('SUM(l.credit - l.debit) amt'))->get();
        $income = $rows->where('type', 'income');
        $expense = $rows->where('type', 'expense')->map(fn ($r) => (object) ['name' => $r->name, 'amt' => -$r->amt]);
        return ['income' => $income->values(), 'expense' => $expense->values(),
            'net_profit' => round($income->sum('amt') - $expense->sum('amt'), 2)];
    }

    public function balanceSheet($asOf): array
    {
        $rows = $this->base()->where('e.entry_date', '<=', $asOf)->groupBy('a.id', 'a.name', 'a.type')
            ->select('a.name', 'a.type', DB::raw('SUM(l.debit - l.credit) bal'))->get();
        $assets = $rows->where('type', 'asset')->map(fn ($r) => ['name' => $r->name, 'amount' => round($r->bal, 2)])->values();
        $liab = $rows->where('type', 'liability')->map(fn ($r) => ['name' => $r->name, 'amount' => round(-$r->bal, 2)])->values();
        $equity = $rows->where('type', 'equity')->map(fn ($r) => ['name' => $r->name, 'amount' => round(-$r->bal, 2)])->values();
        $profit = round(-$rows->whereIn('type', ['income', 'expense'])->sum('bal'), 2);   // current earnings
        $equity->push(['name' => 'Current Period Earnings', 'amount' => $profit]);
        return ['assets' => $assets, 'liabilities' => $liab, 'equity' => $equity,
            'total_assets' => round($assets->sum('amount'), 2), 'total_liab_equity' => round($liab->sum('amount') + $equity->sum('amount'), 2)];
    }

    public function generalLedger(int $accountId, $from, $to): array
    {
        $open = (float) $this->base()->where('l.account_id', $accountId)->where('e.entry_date', '<', $from)->sum(DB::raw('l.debit - l.credit'));
        $run = $open;
        $lines = $this->base()->where('l.account_id', $accountId)->whereBetween('e.entry_date', [$from, $to])
            ->orderBy('e.entry_date')->orderBy('e.id')->select('e.entry_date', 'e.entry_no', 'e.narration', 'l.debit', 'l.credit', 'l.memo')->get()
            ->map(function ($r) use (&$run) {
                $run = round($run + $r->debit - $r->credit, 2);
                return (array) $r + ['balance' => $run];
            });
        return ['opening' => round($open, 2), 'lines' => $lines, 'closing' => round($run, 2)];
    }

    /** Cashbook / Bankbook = general ledger of cash-or-bank accounts. */
    public function cashBook($from, $to, bool $bank = false): Collection
    {
        $ids = DB::table('accounts')->where('business_id', BusinessContext::requireBusinessId())->where('is_cash_or_bank', true)
            ->where('name', $bank ? 'not like' : 'like', '%Cash%')->pluck('id');
        return $ids->mapWithKeys(fn ($id) => [DB::table('accounts')->where('id', $id)->value('name') => $this->generalLedger($id, $from, $to)]);
    }

    /** Customer / supplier ledger (statement). receivable & payable & advances for one party. */
    public function partyLedger(string $type, int $partyId, $from, $to): array
    {
        $q = fn () => $this->base()->where('l.party_type', $type)->where('l.party_id', $partyId);
        $open = (float) $q()->where('e.entry_date', '<', $from)->sum(DB::raw('l.debit - l.credit'));
        $run = $open;
        $rows = $q()->whereBetween('e.entry_date', [$from, $to])->orderBy('e.entry_date')->orderBy('e.id')
            ->select('e.entry_date', 'e.entry_no', 'e.narration', 'a.name as account', 'l.debit', 'l.credit')->get()
            ->map(function ($r) use (&$run) {
                $run = round($run + $r->debit - $r->credit, 2);
                return (array) $r + ['balance' => $run];
            });
        return ['opening' => round($open, 2), 'rows' => $rows, 'closing' => round($run, 2)];
    }

    /** Outstanding per party for the Receivable (customers) or Payable (suppliers) account. */
    public function partyBalances(string $type, string $mapKey): Collection
    {
        $acc = DB::table('account_mappings')->where('business_id', BusinessContext::requireBusinessId())->where('map_key', $mapKey)->value('account_id');
        return $this->base()->where('l.account_id', $acc)->where('l.party_type', $type)->groupBy('l.party_id')
            ->select('l.party_id', DB::raw('SUM(l.debit - l.credit) bal'))->havingRaw('ABS(SUM(l.debit - l.credit)) > 0.004')->get();
    }

    public function stockValuation(): Collection
    {
        return DB::table('stock_balances as s')->join('variations as v', 'v.id', '=', 's.variation_id')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('s.business_id', BusinessContext::requireBusinessId())->select('p.name', 'v.sku', 's.warehouse_id', 's.qty', 's.avg_cost', DB::raw('ROUND(s.qty*s.avg_cost,2) value'))->get();
    }

    /** Inventory GL must equal stock valuation - returns the difference (should be 0). */
    public function inventoryControl(): float
    {
        $acc = DB::table('account_mappings')->where('business_id', BusinessContext::requireBusinessId())->where('map_key', 'inventory')->value('account_id');
        $gl = (float) $this->base()->where('l.account_id', $acc)->sum(DB::raw('l.debit - l.credit'));
        return round($gl - (float) $this->stockValuation()->sum('value'), 2);
    }

    public function salesByDay($from, $to): Collection
    {
        return DB::table('sales')->where('business_id', BusinessContext::requireBusinessId())->where('status', 'approved')
            ->whereBetween('doc_date', [$from, $to])->groupBy('doc_date')->orderBy('doc_date')
            ->select('doc_date', DB::raw('COUNT(*) invoices'), DB::raw('SUM(net_total) total'), DB::raw('SUM(returned) returns'))->get();
    }

    public function productSales($from, $to): Collection
    {
        return DB::table('sale_lines as sl')->join('sales as s', 's.id', '=', 'sl.sale_id')->join('variations as v', 'v.id', '=', 'sl.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')->where('s.business_id', BusinessContext::requireBusinessId())->where('s.status', 'approved')
            ->whereBetween('s.doc_date', [$from, $to])->groupBy('p.name', 'v.sku')
            ->select('p.name', 'v.sku', DB::raw('SUM(sl.qty - sl.returned_qty) qty'), DB::raw('SUM(sl.line_total) amount'))->orderByDesc('amount')->get();
    }
}
