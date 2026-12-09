<?php

namespace App\Http\Controllers;

use App\Models\{Barcode, Customer, Product, Supplier, Variation};
use App\Services\Trade\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CatalogController extends Controller
{
    public function storeProduct(Request $r)
    {
        $this->authorize('product.create');
        $v = $r->validate([
            'name' => 'required|string|max:150', 'unit_id' => 'required|exists:units,id', 'category_id' => 'nullable|exists:categories,id',
            'brand_id' => 'nullable|exists:brands,id', 'tax_rate' => 'nullable|numeric|between:0,100', 'tracks_stock' => 'boolean',
            'service_default' => 'boolean', 'service_default_days' => 'nullable|integer|min:1', 'service_default_terms' => 'nullable|string',
            'image' => 'nullable|image|max:2048',
            'variations' => 'required|array|min:1', 'variations.*.label' => 'nullable|string|max:80',
            'variations.*.sku' => ['required', 'string', 'max:60', Rule::unique('variations', 'sku')->where('business_id', $r->user()->business_id)],
            'variations.*.cost_price' => 'nullable|numeric|min:0', 'variations.*.retail_price' => 'required|numeric|min:0',
            'variations.*.wholesale_price' => 'nullable|numeric|min:0', 'variations.*.reorder_level' => 'nullable|numeric|min:0',
            'variations.*.barcodes' => 'nullable|array', 'variations.*.barcodes.*' => 'string|max:80',
        ]);
        $p = DB::transaction(function () use ($v, $r) {
            $p = Product::create(collect($v)->except('variations', 'image')->all()
                + ['image_path' => $r->file('image')?->store('products', 'public')]);
            foreach ($v['variations'] as $row) {
                $var = $p->variations()->create(collect($row)->except('barcodes')->all() + ['label' => $row['label'] ?? 'Default']);
                foreach (array_unique(($row['barcodes'] ?? []) ?: [$row['sku']]) as $code) {
                    Barcode::create(['variation_id' => $var->id, 'code' => $code]);
                }
            }
            Audit::log('create', 'product', $p->id, null, $p->toArray());
            return $p;
        });
        return response()->json($p->load('variations.barcodes'), 201);
    }

    public function toggleProduct(Product $product)
    {
        $this->authorize('product.edit');
        $old = $product->only('is_active');
        $product->update(['is_active' => !$product->is_active]);
        Audit::log('update', 'product', $product->id, $old, $product->only('is_active'));
        return response()->json(['is_active' => $product->is_active]);
    }

    public function storeParty(Request $r, string $type)
    {
        abort_unless(in_array($type, ['customer', 'supplier'], true), 404);
        $this->authorize($type === 'customer' ? 'sales.create' : 'purchase.create');
        $v = $r->validate(['name' => 'required|string|max:150', 'phone' => 'nullable|string|max:30', 'email' => 'nullable|email', 'address' => 'nullable|string']);
        $m = ($type === 'customer' ? Customer::class : Supplier::class)::create($v);
        Audit::log('create', $type, $m->id, null, $m->toArray());
        return response()->json($m, 201);
    }

    /** Printable barcode labels: ?variation_id=1&copies=12 */
    public function labels(Request $r)
    {
        $this->authorize('product.view');
        $var = Variation::with(['product', 'barcodes'])->findOrFail($r->query('variation_id'));
        return view('print.labels', ['variation' => $var, 'copies' => min((int) $r->query('copies', 1), 500),
            'code' => $var->barcodes->first()?->code ?? $var->sku]);
    }
}
