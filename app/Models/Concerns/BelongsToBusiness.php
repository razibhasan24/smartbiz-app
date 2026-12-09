<?php

namespace App\Models\Concerns;

use App\Support\BusinessContext;
use Illuminate\Database\Eloquent\Builder;

/** Business-level data isolation: every query is scoped, every insert is stamped. */
trait BelongsToBusiness
{
    protected static function bootBelongsToBusiness(): void
    {
        static::addGlobalScope('business', function (Builder $q) {
            if ($id = BusinessContext::businessId()) {
                $q->where($q->getModel()->getTable() . '.business_id', $id);
            }
        });
        static::creating(function ($m) {
            $m->business_id ??= BusinessContext::requireBusinessId();
        });
    }
}
