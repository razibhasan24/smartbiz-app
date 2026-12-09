<?php

namespace App\Http\Controllers;

use App\Services\Ledger\VoucherDesk;
use App\Services\Reports\Books;
use App\Services\Trade\{AdvanceDesk, BankReconcile, StockDocs};
use App\Models\{Advance, Customer, JournalEntry, Supplier};
use DomainException;
use Illuminate\Http\Request;

class BooksController extends Controller
{
    public function __construct(private Books $books, private VoucherDesk $vouchers) {}

    public function report(Request $r, string $name)
    {
        $this->authorize('reports.view');
        $from = $r->query('from', now()->startOfMonth()->toDateString());
        $to = $r->query('to', today()->toDateString());
        $data = match ($name) {
            'trial-balance' => $this->books->trialBalance($to),
            'income-statement' => $this->books->incomeStatement($from, $to),
            'balance-sheet' => $this->books->balanceSheet($to),
            'general-ledger' => $this->books->generalLedger((int) $r->query('account_id'), $from, $to),
            'cashbook' => $this->books->cashBook($from, $to),
            'bankbook' => $this->books->cashBook($from, $to, true),
            'customer-ledger' => $this->books->partyLedger('customer', (int) $r->query('id'), $from, $to),
            'supplier-ledger' => $this->books->partyLedger('supplier', (int) $r->query('id'), $from, $to),
            'receivables' => $this->books->partyBalances('customer', 'accounts_receivable'),
            'payables' => $this->books->partyBalances('supplier', 'accounts_payable'),
            'stock-valuation' => $this->books->stockValuation(),
            'daily-sales' => $this->books->salesByDay($from, $to),
            'product-sales' => $this->books->productSales($from, $to),
            default => abort(404),
        };
        return view('reports.show', ['title' => str_replace('-', ' ', ucfirst($name)), 'data' => $data, 'from' => $from, 'to' => $to]);
    }

    public function voucher(Request $r)
    {
        $this->authorize('voucher.post');
        $v = $r->validate(['kind' => 'required|in:payment,receipt,contra,journal', 'date' => 'required|date', 'note' => 'nullable|string|max:200',
            'cash_account' => 'required_unless:kind,journal|integer|exists:accounts,id', 'other_account' => 'required_unless:kind,journal|integer|exists:accounts,id',
            'amount' => 'required_unless:kind,journal|numeric|gt:0',
            'lines' => 'required_if:kind,journal|array', 'lines.*.account' => 'required_with:lines|integer|exists:accounts,id',
            'lines.*.dr' => 'nullable|numeric|min:0', 'lines.*.cr' => 'nullable|numeric|min:0']);
        try {
            $e = match ($v['kind']) {
                'payment' => $this->vouchers->payment($v['cash_account'], $v['other_account'], $v['amount'], $v['date'], $v['note'] ?? null),
                'receipt' => $this->vouchers->receipt($v['cash_account'], $v['other_account'], $v['amount'], $v['date'], $v['note'] ?? null),
                'contra' => $this->vouchers->contra($v['cash_account'], $v['other_account'], $v['amount'], $v['date'], $v['note'] ?? null),
                'journal' => $this->vouchers->journal($v['lines'], $v['date'], $v['note'] ?? null),
            };
        } catch (DomainException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }
        return response()->json(['entry_no' => $e->entry_no, 'total' => $e->total], 201);
    }

    public function reverseVoucher(Request $r, JournalEntry $entry)
    {
        $this->authorize('voucher.reverse');
        $r->validate(['reason' => 'required|string|max:200']);
        try {
            $this->vouchers->reverse($entry, $r->reason);
        } catch (DomainException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }
        return response()->json(['ok' => true]);
    }

    public function advance(Request $r, AdvanceDesk $desk)
    {
        $this->authorize('advance.create');
        $v = $r->validate(['party_type' => 'required|in:customer,supplier', 'party_id' => 'required|integer', 'amount' => 'required|numeric|gt:0',
            'cash_account_id' => 'required|integer|exists:accounts,id', 'method' => 'required|in:cash,bank,mobile', 'date' => 'required|date', 'note' => 'nullable|string|max:200']);
        $model = $v['party_type'] === 'customer' ? Customer::class : Supplier::class;
        $model::findOrFail($v['party_id']);
        $a = $desk->receive($v['party_type'], $v['party_id'], $v['amount'], $v['cash_account_id'], $v['method'], $v['date'], $v['note'] ?? null);
        return response()->json($a->only('id', 'receipt_no', 'amount'), 201);
    }

    public function refundAdvance(Request $r, Advance $advance, AdvanceDesk $desk)
    {
        $this->authorize('advance.refund');
        $v = $r->validate(['amount' => 'required|numeric|gt:0', 'cash_account_id' => 'required|integer|exists:accounts,id', 'date' => 'required|date']);
        try {
            $desk->refund($advance, $v['amount'], $v['cash_account_id'], $v['date']);
        } catch (DomainException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }
        return response()->json(['ok' => true]);
    }

    public function adjustStock(Request $r, StockDocs $docs)
    {
        $this->authorize('stock.adjust');
        $v = $r->validate(['warehouse_id' => 'required|integer|exists:warehouses,id', 'type' => 'required|in:adjustment,damage', 'reason' => 'required|string|max:200',
            'date' => 'required|date', 'lines' => 'required|array|min:1', 'lines.*.variation_id' => 'required|integer|exists:variations,id', 'lines.*.qty_change' => 'required|numeric']);
        try {
            return response()->json(['id' => $docs->adjust($v['warehouse_id'], $v['type'], $v['lines'], $v['reason'], $v['date'])], 201);
        } catch (DomainException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }
    }

    public function transferStock(Request $r, StockDocs $docs)
    {
        $this->authorize('stock.transfer');
        $v = $r->validate(['from' => 'required|integer|exists:warehouses,id', 'to' => 'required|integer|exists:warehouses,id', 'date' => 'required|date',
            'lines' => 'required|array|min:1', 'lines.*.variation_id' => 'required|integer|exists:variations,id', 'lines.*.qty' => 'required|numeric|gt:0']);
        try {
            return response()->json(['id' => $docs->transfer($v['from'], $v['to'], $v['lines'], $v['date'])], 201);
        } catch (DomainException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }
    }

    public function reconcile(Request $r, BankReconcile $rec)
    {
        $this->authorize('accounts.view');
        $v = $r->validate(['account_id' => 'required|integer|exists:accounts,id', 'statement_date' => 'required|date', 'statement_balance' => 'required|numeric',
            'cleared' => 'array', 'cleared.*' => 'integer']);
        return response()->json(['id' => $rec->finish($v['account_id'], $v['statement_date'], $v['statement_balance'], $v['cleared'] ?? [])]);
    }
}
