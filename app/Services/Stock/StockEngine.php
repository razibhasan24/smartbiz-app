<?php

namespace App\Services\Stock;

use App\Enums\MovementKind;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Support\BusinessContext;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Moving-average stock per (warehouse, variation). Every change writes a movement row and
 * runs inside the caller's DB transaction with a row lock, so concurrent sales cannot oversell.
 */
class StockEngine
{
    public function receive(int $wh, int $var, float $qty, float $cost, MovementKind $kind, $date, string $srcType, int $srcId, ?string $srcNo = null, bool $reversal = false): float
    {
        if ($qty <= 0) {
            return 0.0;
        }
        $bal = $this->lock($wh, $var);
        $newQty = $bal->qty + $qty;
        $bal->avg_cost = $newQty > 0 ? round((max($bal->qty, 0) * $bal->avg_cost + $qty * $cost) / (max($bal->qty, 0) + $qty), 4) : $cost;
        $bal->qty = round($newQty, 3);
        $bal->save();
        return $this->record($bal, $kind, $date, $qty, 0, $cost, $srcType, $srcId, $srcNo, $reversal);
    }

    /** @return array{0:float,1:float} [unit cost used, value] */
    public function issue(int $wh, int $var, float $qty, MovementKind $kind, $date, string $srcType, int $srcId, ?string $srcNo = null, ?float $cost = null, bool $reversal = false): array
    {
        if ($qty <= 0) {
            return [0.0, 0.0];
        }
        $bal = $this->lock($wh, $var);
        if ($bal->qty + 0.0005 < $qty && !$this->negativeAllowed()) {
            throw new DomainException("Insufficient stock (variation #{$var}): have {$bal->qty}, need {$qty}.");
        }
        $cost ??= $bal->avg_cost;
        $bal->qty = round($bal->qty - $qty, 3);
        $bal->save();
        return [$cost, $this->record($bal, $kind, $date, 0, $qty, $cost, $srcType, $srcId, $srcNo, $reversal)];
    }

    public function transfer(int $from, int $to, int $var, float $qty, $date, int $docId, string $docNo): void
    {
        [$cost] = $this->issue($from, $var, $qty, MovementKind::TransferOut, $date, 'transfer', $docId, $docNo);
        $this->receive($to, $var, $qty, $cost, MovementKind::TransferIn, $date, 'transfer', $docId, $docNo);
    }

    /** Undo all live movements of a document (opposite direction, same cost). Returns [in value, out value]. */
    public function reverseSource(string $srcType, int $srcId): array
    {
        $rows = StockMovement::where('source_type', $srcType)->where('source_id', $srcId)
            ->where('is_reversal', false)->whereNull('reversed_at')->orderByDesc('id')->lockForUpdate()->get();
        $in = $out = 0.0;
        foreach ($rows as $m) {
            if ($m->qty_in > 0) {
                $out += $this->issue($m->warehouse_id, $m->variation_id, (float) $m->qty_in, $m->kind === 'opening' ? MovementKind::Adjustment : MovementKind::from($m->kind),
                    $m->moved_on, $srcType, $srcId, $m->source_no, (float) $m->unit_cost, true)[1];
            }
            if ($m->qty_out > 0) {
                $in += $this->receive($m->warehouse_id, $m->variation_id, (float) $m->qty_out, (float) $m->unit_cost, MovementKind::from($m->kind),
                    $m->moved_on, $srcType, $srcId, $m->source_no, true);
            }
            $m->update(['reversed_at' => now()]);
        }
        return ['in' => round($in, 2), 'out' => round($out, 2)];
    }

    public function onHand(int $var, ?int $wh = null): float
    {
        return (float) StockBalance::where('variation_id', $var)->when($wh, fn ($q) => $q->where('warehouse_id', $wh))->sum('qty');
    }

    private function lock(int $wh, int $var): StockBalance
    {
        $biz = BusinessContext::requireBusinessId();
        StockBalance::firstOrCreate(['warehouse_id' => $wh, 'variation_id' => $var], ['business_id' => $biz]);
        return StockBalance::where('warehouse_id', $wh)->where('variation_id', $var)->lockForUpdate()->first();
    }

    private function record(StockBalance $bal, MovementKind $kind, $date, float $in, float $out, float $cost, string $srcType, int $srcId, ?string $srcNo, bool $rev): float
    {
        $value = round(($in ?: $out) * $cost, 2);
        StockMovement::create([
            'warehouse_id' => $bal->warehouse_id, 'variation_id' => $bal->variation_id, 'kind' => $kind->value,
            'moved_on' => $date, 'qty_in' => $in, 'qty_out' => $out, 'unit_cost' => $cost, 'value' => $value,
            'balance_after' => $bal->qty, 'source_type' => $srcType, 'source_id' => $srcId, 'source_no' => $srcNo,
            'is_reversal' => $rev, 'created_by' => auth()->id(),
        ]);
        return $value;
    }

    private function negativeAllowed(): bool
    {
        return DB::table('settings')->where('business_id', BusinessContext::requireBusinessId())
            ->where('key', 'stock.allow_negative')->value('value') === '1';
    }
}
