<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckoutRequest;
use App\Models\Sale;
use App\Models\Variation;
use App\Services\Trade\OfflineSync;
use App\Services\Trade\PosCheckout;
use DomainException;
use Illuminate\Http\Request;

class PosController extends Controller
{
    public function __construct(private PosCheckout $pos) {}

    public function screen()
    {
        $this->authorize('sales.create');
        return view('pos.screen');
    }

    public function search(Request $r)
    {
        $this->authorize('sales.view');
        return Variation::lookup(trim((string) $r->query('q')))->map(fn ($v) => [
            'variation_id' => $v->id, 'name' => $v->product->name . ($v->label !== 'Default' ? " ({$v->label})" : ''),
            'sku' => $v->sku, 'price' => $v->retail_price, 'wholesale' => $v->wholesale_price, 'tax_rate' => $v->product->tax_rate,
            'service_default' => $v->product->service_default, 'service_days' => $v->product->service_default_days,
            'service_terms' => $v->product->service_default_terms,
        ]);
    }

    public function store(CheckoutRequest $r)
    {
        $data = $r->validated() + ['branch_id' => $r->user()->branch_id];
        try {
            $sale = $this->pos->checkout($data);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        if ($sale->customer_id) {
            $c = \App\Models\Customer::find($sale->customer_id);
            app(\App\Services\Notify\SmsDesk::class)->queue($sale->business_id, 'sale_invoice', $c?->phone,
                ['customer' => $c?->name, 'doc_no' => $sale->doc_no, 'amount' => $sale->net_total, 'due' => $sale->balance_due]);
        }
        return response()->json(['id' => $sale->id, 'doc_no' => $sale->doc_no, 'balance_due' => $sale->balance_due, 'print' => route('sales.print', $sale)]);
    }

    public function cancel(Request $r, Sale $sale)
    {
        $this->authorize('sales.cancel');
        $r->validate(['reason' => 'required|string|max:200']);
        try {
            $this->pos->cancel($sale, $r->reason);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['ok' => true]);
    }

    public function sync(Request $r, OfflineSync $sync)
    {
        $this->authorize('sales.create');
        $r->validate(['carts' => 'required|array|max:100', 'carts.*.client_uuid' => 'required|uuid']);
        $carts = collect($r->input('carts'))->map(fn ($c) => $c + ['branch_id' => $r->user()->branch_id])->all();
        return response()->json(['results' => $sync->push($carts)]);
    }

    public function print(Sale $sale)
    {
        $this->authorize('sales.view');
        $dup = \DB::table('print_logs')->where('doc_type', 'sale')->where('doc_id', $sale->id)->exists();
        \DB::table('print_logs')->insert(['business_id' => $sale->business_id, 'doc_type' => 'sale', 'doc_id' => $sale->id, 'user_id' => auth()->id(),
            'is_duplicate' => $dup, 'width_mm' => (int) request('width', 80) === 58 ? 58 : 80]);
        return view('pos.receipt', ['duplicate' => $dup, 'sale' => $sale->load('lines.variation.product'), 'width' => request('width', 80)]);
    }
}
