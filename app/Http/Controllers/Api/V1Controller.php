<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutRequest;
use App\Models\{Customer, Product, Purchase, Sale, Service, Supplier, Variation};
use App\Services\Reports\Books;
use App\Services\Trade\PosCheckout;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** /api/v1 - Sanctum token auth, per-route permission checks, throttled in routes/api.php */
class V1Controller extends Controller
{
    public function login(Request $r)
    {
        $r->validate(['email' => 'required|email', 'password' => 'required', 'device' => 'required|string|max:60']);
        if (!Auth::attempt($r->only('email', 'password'))) {
            return response()->json(['message' => 'Invalid credentials'], 401);
        }
        $u = Auth::user();
        return ['token' => $u->createToken($r->device)->plainTextToken, 'user' => $u->only('id', 'name', 'business_id', 'branch_id')];
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()->delete();
        return ['ok' => true];
    }

    public function products(Request $r)
    {
        $this->authorize('product.view');
        return Variation::with('product:id,name,tax_rate')->when($r->q, fn ($q) => $q->where('sku', 'like', "%{$r->q}%")
            ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$r->q}%")))->paginate(50);
    }

    public function customers(Request $r)
    {
        $this->authorize('sales.view');
        return Customer::when($r->q, fn ($q) => $q->where('name', 'like', "%{$r->q}%")->orWhere('phone', 'like', "%{$r->q}%"))->paginate(50);
    }

    public function suppliers()
    {
        $this->authorize('purchase.view');
        return Supplier::paginate(50);
    }

    public function sales(Request $r)
    {
        $this->authorize('sales.view');
        return Sale::where('branch_id', $r->user()->branch_id)->latest('doc_date')->latest('id')->paginate(30);
    }

    public function createSale(CheckoutRequest $r, PosCheckout $pos)
    {
        try {
            $sale = $pos->checkout($r->validated() + ['branch_id' => $r->user()->branch_id]);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json($sale->only('id', 'doc_no', 'net_total', 'balance_due', 'status'), 201);
    }

    public function purchases(Request $r)
    {
        $this->authorize('purchase.view');
        return Purchase::where('branch_id', $r->user()->branch_id)->latest('doc_date')->paginate(30);
    }

    public function stock(Request $r)
    {
        $this->authorize('stock.view');
        return DB::table('stock_balances')->where('business_id', $r->user()->business_id)
            ->when($r->warehouse_id, fn ($q) => $q->where('warehouse_id', $r->warehouse_id))->paginate(100);
    }

    public function payments(Request $r)
    {
        $this->authorize('sales.view');
        return DB::table('doc_payments')->where('business_id', $r->user()->business_id)->latest('paid_on')->paginate(50);
    }

    public function serviceHistory(Request $r)
    {
        $this->authorize('service.manage');
        return Service::with(['sale:id,doc_no', 'customer:id,name,phone', 'histories'])
            ->when($r->serial, fn ($q) => $q->where('serial_no', $r->serial))->when($r->customer_id, fn ($q) => $q->where('customer_id', $r->customer_id))->paginate(30);
    }

    public function report(Request $r, Books $books, string $name)
    {
        $this->authorize('reports.view');
        $from = $r->query('from', now()->startOfMonth()->toDateString());
        $to = $r->query('to', today()->toDateString());
        return match ($name) {
            'trial-balance' => $books->trialBalance($to),
            'profit-loss' => $books->incomeStatement($from, $to),
            'balance-sheet' => $books->balanceSheet($to),
            'daily-sales' => $books->salesByDay($from, $to),
            'product-sales' => $books->productSales($from, $to),
            'stock-valuation' => $books->stockValuation(),
            default => abort(404),
        };
    }
}
