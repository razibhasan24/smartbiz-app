<?php

namespace App\Jobs;

use App\Services\Notify\SmsDesk;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SendSmsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;
    public array $backoff = [60, 300];

    public function __construct(public int $logId) {}

    public function handle(SmsDesk $sms): void
    {
        $sms->deliver($this->logId);
    }
}
