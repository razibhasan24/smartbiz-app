<?php

namespace App\Console\Commands;

use App\Services\Care\ServiceProvisioner;
use App\Services\Notify\SmsDesk;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Schedule daily: $schedule->command('care:daily')->dailyAt('08:00'); */
class RunDailyCare extends Command
{
    protected $signature = 'care:daily';
    protected $description = 'Expire lapsed services, queue expiry reminders and customer due reminders';

    public function handle(ServiceProvisioner $svc, SmsDesk $sms): int
    {
        $this->info('Expired: ' . $svc->expireLapsed());
        $due = DB::table('service_reminders as r')->join('services as s', 's.id', '=', 'r.service_id')->join('customers as c', 'c.id', '=', 's.customer_id')
            ->where('r.state', 'queued')->whereDate('r.remind_on', '<=', today())->where('s.status', 'active')
            ->select('r.id', 's.business_id', 's.expires_on', 'c.name', 'c.phone', 's.serial_no')->get();
        foreach ($due as $r) {
            $ok = $sms->queue($r->business_id, 'service_expiry', $r->phone, ['customer' => $r->name, 'date' => $r->expires_on, 'serial' => $r->serial_no]);
            DB::table('service_reminders')->where('id', $r->id)->update(['state' => $ok ? 'sent' : 'failed', 'sent_at' => now(), 'attempts' => DB::raw('attempts+1')]);
        }
        // EMI installments due in 3 days or overdue (customers only)
        $inst = DB::table('emi_installments as i')->join('emi_plans as p', 'p.id', '=', 'i.emi_plan_id')->join('customers as c', 'c.id', '=', 'p.party_id')
            ->where('p.party_type', 'customer')->where('p.status', 'active')->where('i.status', '!=', 'paid')->where('i.due_date', '<=', today()->addDays(3))
            ->select('p.business_id', 'p.plan_no', 'i.no', 'i.due_date', 'i.amount', 'c.name', 'c.phone')->get();
        foreach ($inst as $r) {
            $sms->queue($r->business_id, 'emi_reminder', $r->phone, ['customer' => $r->name, 'doc_no' => $r->plan_no, 'amount' => $r->amount, 'date' => $r->due_date]);
        }
        return self::SUCCESS;
    }
}
