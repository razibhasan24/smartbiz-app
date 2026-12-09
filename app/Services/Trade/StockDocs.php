<?php

namespace App\Services\Trade;

use App\Enums\MapKey;
use App\Enums\MovementKind;
use App\Models\StockBalance;
use App\Services\Ledger\AccountResolver;
use App\Services\Ledger\Ledger;
use App\Services\Stock\StockEngine;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * ADJUSTMENT / DAMAGE  (qty_change signed, valued at current average cost)
 *   loss: Dr Stock Loss & Damage  Cr Inventory      gain: Dr Inventory  Cr Stock Adjustment Gain
 * TRANSFER between warehouses: moves quantity at average cost; one Inventory account => no journal needed.
 */
class StockDocs
{
    public function __construct(private StockEngine $stock, private Ledger $ledger, private AccountResolver $map) {}

    public function adjust(int $wh, string $type, array $lines, string $reason, $date): int
    {
        if (!in_array($type, ['adjustment', 'damage'], true)) {
            throw new DomainException('Unknown adjustment type.');
        }
        return DB::transaction(function () use ($wh, $type, $lines, $reason, $date) {
            $id = DB::table('stock_adjustments')->insertGetId(['business_id' => auth()->user()->business_id, 'warehouse_id' => $wh,
                'doc_no' => Numbering::next($type === 'damage' ? 'DMG' : 'ADJ', 'stock_adjustments'), 'doc_date' => $date, 'type' => $type,
                'reason' => $reason, 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            $no = DB::table('stock_adjustments')->where('id', $id)->value('doc_no');
            $gain = $loss = 0.0;
            foreach ($lines as $l) {
                $qty = (float) $l['qty_change'];
                if ($type === 'damage' && $qty > 0) {
                    throw new DomainException('Damage quantity must be negative.');
                }
                $cost = (float) (StockBalance::where('warehouse_id', $wh)->where('variation_id', $l['variation_id'])->value('avg_cost') ?? 0);
                if ($qty > 0) {
                    $gain += $this->stock->receive($wh, $l['variation_id'], $qty, $cost, MovementKind::Adjustment, $date, 'stock_adjustment', $id, $no);
                } elseif ($qty < 0) {
                    $loss += $this->stock->issue($wh, $l['variation_id'], -$qty, $type === 'damage' ? MovementKind::Damage : MovementKind::Adjustment, $date, 'stock_adjustment', $id, $no)[1];
                }
                DB::table('stock_adjustment_lines')->insert(['stock_adjustment_id' => $id, 'variation_id' => $l['variation_id'], 'qty_change' => $qty, 'unit_cost' => $cost]);
            }
            $this->ledger->post('stock_adjustment', $id, 'main', $date, [
                ['account' => $this->map->for(MapKey::Inventory), 'dr' => $gain],
                ['account' => $this->map->for(MapKey::StockGain), 'cr' => $gain],
                ['account' => $this->map->for(MapKey::StockLoss), 'dr' => $loss],
                ['account' => $this->map->for(MapKey::Inventory), 'cr' => $loss],
            ], ['narration' => "Stock {$type} {$no}: {$reason}"]);
            DB::table('stock_adjustments')->where('id', $id)->update(['net_value' => round($gain - $loss, 2)]);
            Audit::log('create', 'stock_adjustment', $id, null, ['gain' => $gain, 'loss' => $loss]);
            return $id;
        });
    }

    public function transfer(int $from, int $to, array $lines, $date): int
    {
        if ($from === $to) {
            throw new DomainException('Choose two different warehouses.');
        }
        return DB::transaction(function () use ($from, $to, $lines, $date) {
            $id = DB::table('stock_transfers')->insertGetId(['business_id' => auth()->user()->business_id, 'from_warehouse_id' => $from, 'to_warehouse_id' => $to,
                'doc_no' => Numbering::next('TRF', 'stock_transfers'), 'doc_date' => $date, 'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            $no = DB::table('stock_transfers')->where('id', $id)->value('doc_no');
            foreach ($lines as $l) {
                $this->stock->transfer($from, $to, $l['variation_id'], (float) $l['qty'], $date, $id, $no);
                DB::table('stock_transfer_lines')->insert(['stock_transfer_id' => $id, 'variation_id' => $l['variation_id'], 'qty' => $l['qty']]);
            }
            Audit::log('create', 'stock_transfer', $id);
            return $id;
        });
    }

    /** Variations at or below their reorder level in any warehouse. */
    public function lowStock()
    {
        return DB::table('stock_balances as s')->join('variations as v', 'v.id', '=', 's.variation_id')
            ->whereColumn('s.qty', '<=', 'v.reorder_level')->where('v.reorder_level', '>', 0)
            ->select('v.sku', 's.warehouse_id', 's.qty', 'v.reorder_level')->get();
    }
}
