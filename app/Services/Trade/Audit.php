<?php

namespace App\Services\Trade;

use App\Models\AuditLog;

class Audit
{
    public static function log(string $action, string $module, ?int $recordId, ?array $old = null, ?array $new = null): void
    {
        $u = auth()->user();
        AuditLog::create([
            'business_id' => $u?->business_id, 'branch_id' => $u?->branch_id, 'user_id' => $u?->id,
            'action' => $action, 'module' => $module, 'record_id' => $recordId, 'old_values' => $old, 'new_values' => $new,
            'ip' => request()?->ip(), 'user_agent' => substr((string) request()?->userAgent(), 0, 250),
        ]);
    }
}
