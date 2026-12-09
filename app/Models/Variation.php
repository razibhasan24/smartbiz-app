<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class Variation extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];

    public function product() { return $this->belongsTo(Product::class); }
    public function barcodes() { return $this->hasMany(Barcode::class); }

    /** Fast POS lookup: exact barcode or SKU first, then name search. */
    public static function lookup(string $term, int $limit = 20)
    {
        $exact = static::query()
            ->where(fn ($q) => $q->where('sku', $term)->orWhereHas('barcodes', fn ($b) => $b->where('code', $term)))
            ->with('product')->limit($limit)->get();
        if ($exact->isNotEmpty()) {
            return $exact;
        }
        return static::query()->whereHas('product', fn ($p) => $p->where('name', 'like', "%{$term}%")->where('is_active', true))
            ->with('product')->limit($limit)->get();
    }
}
