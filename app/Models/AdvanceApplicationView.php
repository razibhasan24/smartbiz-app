<?php

namespace App\Models;

use Illuminate\Support\Facades\DB;

/** Read helper over advance_applications (kept out of Eloquent: rows are created through AdvanceDesk). */
class AdvanceApplicationView
{
    public static function forTarget(string $type, int $id): float
    {
        return (float) DB::table('advance_applications')->where('target_type', $type)->where('target_id', $id)
            ->whereNull('voided_at')->sum('amount');
    }
}
