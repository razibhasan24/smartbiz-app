<?php

namespace App\Services\Trade;

use App\Enums\DocStatus;
use App\Enums\MapKey;
use App\Enums\MovementKind;
use App\Models\OpeningStock;
use App\Services\Ledger\AccountResolver;
use App\Services\Ledger\Ledger;
use App\Services\Stock\StockEngine;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Opening stock is an inventory transaction.
 * Approval:  Dr Inventory  /  Cr Opening Balance Equity   (value = sum qty * cost)
 * Stock:     one 'opening' movement per line.
 * Guard:     posted_flag unique per warehouse blocks a second posting.
 */
class OpeningStockDesk
{
    public function __construct(private Ledger $ledger, private StockEngine $stock, private AccountResolver $map) {}

    public function draft(int $warehouseId, string $asOf, array $lines): OpeningStock
    {
        if (!$lines) {
            throw new DomainException('Add at least one product.');
        }
        return DB::transaction(function () use ($warehouseId, $asOf, $lines) {
            $doc = OpeningStock::create(['warehouse_id' => $warehouseId, 'doc_no' => Numbering::next('OPN', 'opening_stocks'),
                'as_of' => $asOf, 'status' => DocStatus::Pending->value, 'created_by' => auth()->id(),
                'total_value' => round(collect($lines)->sum(fn ($l) => $l['qty'] * $l['unit_cost']), 2)]);
            DB::table('opening_stock_lines')->insert(collect($lines)->map(fn ($l) => [
                'opening_stock_id' => $doc->id, 'variation_id' => $l['variation_id'], 'qty' => $l['qty'], 'unit_cost' => $l['unit_cost']])->all());
            Audit::log('create', 'opening_stock', $doc->id, null, $doc->toArray());
            return $doc;
        });
    }

    public function approve(OpeningStock $doc): void
    {
        DB::transaction(function () use ($doc) {
            $doc = OpeningStock::lockForUpdate()->findOrFail($doc->id);
            if ($doc->status === DocStatus::Approved->value) {
                throw new DomainException('Opening stock already posted.');
            }
            $flag = "wh{$doc->warehouse_id}";
            if (OpeningStock::where('posted_flag', "{$doc->business_id}:{$flag}")->exists()) {
                throw new DomainException('An opening stock is already posted for this warehouse. Use Stock Adjustment for changes.');
            }
            $value = 0;
            foreach (DB::table('opening_stock_lines')->where('opening_stock_id', $doc->id)->get() as $l) {
                $value += $this->stock->receive($doc->warehouse_id, $l->variation_id, (float) $l->qty, (float) $l->unit_cost,
                    MovementKind::Opening, $doc->as_of, 'opening_stock', $doc->id, $doc->doc_no);
            }
            $this->ledger->post('opening_stock', $doc->id, 'main', $doc->as_of, [
                ['account' => $this->map->for(MapKey::Inventory), 'dr' => $value],
                ['account' => $this->map->for(MapKey::OpeningEquity), 'cr' => $value],
            ], ['kind' => 'opening', 'narration' => "Opening stock {$doc->doc_no}"]);
            $doc->update(['status' => DocStatus::Approved->value, 'approved_by' => auth()->id(), 'approved_at' => now(),
                'posted_flag' => "{$doc->business_id}:{$flag}", 'total_value' => round($value, 2)]);
            Audit::log('approve', 'opening_stock', $doc->id);
        });
    }
}
