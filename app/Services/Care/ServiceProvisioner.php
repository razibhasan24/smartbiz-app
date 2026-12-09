<?php

namespace App\Services\Care;

use App\Models\Sale;
use App\Models\Service;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Turns the optional "service" block of a sale line into service records.
 * Nothing is created when service.required is false.
 */
class ServiceProvisioner
{
    public static function expiry($start, int $value, string $unit): Carbon
    {
        $d = Carbon::parse($start)->startOfDay();
        return $unit === 'months' ? $d->addMonthsNoOverflow($value) : $d->addDays($value);
    }

    /** @param array $cfg required, starts_on, duration, unit, type_id, description, terms, charge, remind_days, serials[] */
    public function provision(Sale $sale, $saleLine, array $cfg): int
    {
        if (!($cfg['required'] ?? false)) {
            return 0;
        }
        $value = (int) ($cfg['duration'] ?? 0);
        if ($value <= 0) {
            throw new DomainException('Service duration must be greater than zero.');
        }
        $unit = ($cfg['unit'] ?? 'days') === 'months' ? 'months' : 'days';
        $start = Carbon::parse($cfg['starts_on'] ?? $sale->doc_date);
        $expires = self::expiry($start, $value, $unit);
        $targets = array_values(array_filter($cfg['serials'] ?? [])) ?: [null];
        $perUnitCharge = round(((float) ($cfg['charge'] ?? 0)) / count($targets), 2);

        $made = 0;
        foreach ($targets as $serial) {
            if (Service::where('sale_line_id', $saleLine->id)->where('serial_no', $serial)->exists()) {
                continue; // never duplicate on re-approval
            }
            $svc = Service::create([
                'branch_id' => $sale->branch_id, 'sale_id' => $sale->id, 'sale_line_id' => $saleLine->id, 'customer_id' => $sale->customer_id,
                'variation_id' => $saleLine->variation_id, 'service_type_id' => $cfg['type_id'] ?? null, 'serial_no' => $serial,
                'starts_on' => $start->toDateString(), 'duration_value' => $value, 'duration_unit' => $unit,
                'expires_on' => $expires->toDateString(), 'charge' => $perUnitCharge, 'status' => 'active',
                'remind_days_before' => (int) ($cfg['remind_days'] ?? 7),
            ]);
            DB::table('service_details')->insert(['service_id' => $svc->id, 'description' => $cfg['description'] ?? null, 'terms' => $cfg['terms'] ?? null]);
            $this->history($svc->id, 'created', null, 'active', "Auto-created from {$sale->doc_no}");
            $this->scheduleReminder($svc);
            $made++;
        }
        return $made;
    }

    public function scheduleReminder(Service $svc): void
    {
        $on = $svc->expires_on->copy()->subDays($svc->remind_days_before);
        if ($on->lt(today())) {
            $on = today();
        }
        DB::table('service_reminders')->updateOrInsert(['service_id' => $svc->id, 'remind_on' => $on->toDateString(), 'channel' => 'sms'],
            ['state' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function changeStatus(Service $svc, string $to, ?string $note = null): void
    {
        $from = $svc->status;
        $svc->update(['status' => $to]);
        $this->history($svc->id, 'status_changed', $from, $to, $note);
    }

    public function cancelForSale(int $saleId, string $reason, ?array $lineIds = null): void
    {
        $q = Service::where('sale_id', $saleId)->whereNotIn('status', ['cancelled']);
        if ($lineIds) {
            $q->whereIn('sale_line_id', $lineIds);
        }
        foreach ($q->get() as $svc) {
            $this->changeStatus($svc, 'cancelled', $reason);
            DB::table('service_reminders')->where('service_id', $svc->id)->where('state', 'queued')->delete();
        }
    }

    /** Daily job: flip lapsed services to expired. */
    public function expireLapsed(): int
    {
        $n = 0;
        foreach (Service::withoutGlobalScopes()->where('status', 'active')->whereDate('expires_on', '<', today())->get() as $svc) {
            $svc->update(['status' => 'expired']);
            $this->history($svc->id, 'status_changed', 'active', 'expired', 'Expiry date passed');
            $n++;
        }
        return $n;
    }

    private function history(int $id, string $event, ?string $from, ?string $to, ?string $note): void
    {
        DB::table('service_histories')->insert(['service_id' => $id, 'event' => $event, 'from_status' => $from, 'to_status' => $to,
            'note' => $note, 'user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
    }
}
