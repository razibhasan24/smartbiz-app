<?php

namespace App\Services\Trade;

use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;

class Numbering
{
    /** Next running number like INV-2026-000012, locked per business+table so two cashiers never collide. */
    public static function next(string $prefix, string $table, string $column = 'doc_no'): string
    {
        $biz = BusinessContext::requireBusinessId();
        $like = $prefix . '-' . now()->year . '-%';
        $last = DB::table($table)->where('business_id', $biz)->where($column, 'like', $like)->lockForUpdate()->orderByDesc('id')->value($column);
        $n = $last ? ((int) substr($last, strrpos($last, '-') + 1)) + 1 : 1;
        return $prefix . '-' . now()->year . '-' . str_pad((string) $n, 6, '0', STR_PAD_LEFT);
    }
}
