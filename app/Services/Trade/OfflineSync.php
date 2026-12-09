<?php

namespace App\Services\Trade;

use Illuminate\Support\Facades\DB;
use Throwable;

/** Replays queued offline carts. UUID makes every replay safe; failures are logged, never retried silently as duplicates. */
class OfflineSync
{
    public function __construct(private PosCheckout $pos) {}

    public function push(array $carts): array
    {
        $report = [];
        foreach ($carts as $cart) {
            $uuid = $cart['client_uuid'] ?? null;
            try {
                $existing = $uuid ? DB::table('sales')->where('client_uuid', $uuid)->exists() : false;
                $sale = $this->pos->checkout($cart);
                if (!$existing) {
                    DB::table('sync_logs')->insert(['business_id' => $sale->business_id, 'client_uuid' => $uuid, 'outcome' => 'created',
                        'sale_id' => $sale->id, 'created_at' => now(), 'updated_at' => now()]);
                }
                $report[] = ['client_uuid' => $uuid, 'status' => $existing ? 'duplicate' : 'created', 'doc_no' => $sale->doc_no];
            } catch (Throwable $e) {
                // e.g. stock changed while offline -> conflict, needs a human
                DB::table('sync_logs')->insert(['business_id' => auth()->user()->business_id, 'client_uuid' => (string) $uuid,
                    'outcome' => 'conflict', 'detail' => $e->getMessage(), 'created_at' => now(), 'updated_at' => now()]);
                $report[] = ['client_uuid' => $uuid, 'status' => 'conflict', 'message' => $e->getMessage()];
            }
        }
        return $report;
    }
}
