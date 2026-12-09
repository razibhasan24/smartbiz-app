<?php

namespace App\Services\Notify;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Queue-first SMS: queue() only writes a log row; SendSmsJob delivers and retries failures. */
class SmsDesk
{
    public function queue(int $businessId, string $event, ?string $phone, array $vars): ?int
    {
        if (!$phone || !DB::table('sms_settings')->where('business_id', $businessId)->where('enabled', true)->exists()) {
            return null;
        }
        $tpl = DB::table('sms_templates')->where('business_id', $businessId)->where('event', $event)->value('body');
        if (!$tpl) {
            return null;
        }
        $body = strtr($tpl, collect($vars)->mapWithKeys(fn ($v, $k) => ['{' . $k . '}' => $v])->all());
        $id = DB::table('sms_logs')->insertGetId(['business_id' => $businessId, 'event' => $event, 'phone' => $phone, 'body' => $body,
            'created_at' => now(), 'updated_at' => now()]);
        \App\Jobs\SendSmsJob::dispatch($id);
        return $id;
    }

    public function deliver(int $logId): void
    {
        $log = DB::table('sms_logs')->find($logId);
        if (!$log || $log->state === 'sent') {
            return;
        }
        $cfg = DB::table('sms_settings')->where('business_id', $log->business_id)->first();
        DB::table('sms_logs')->where('id', $logId)->increment('attempts');
        try {
            $res = Http::timeout(10)->asForm()->post($cfg->endpoint, ['api_key' => $cfg->api_key, 'sender' => $cfg->sender_id, 'to' => $log->phone, 'message' => $log->body]);
            $res->throw();
            DB::table('sms_logs')->where('id', $logId)->update(['state' => 'sent', 'sent_at' => now(), 'error' => null, 'updated_at' => now()]);
        } catch (\Throwable $e) {
            DB::table('sms_logs')->where('id', $logId)->update(['state' => 'failed', 'error' => substr($e->getMessage(), 0, 500), 'updated_at' => now()]);
            throw $e; // let the queue retry
        }
    }
}
