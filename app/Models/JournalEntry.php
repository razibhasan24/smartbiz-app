<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Posted entries are append-only: update/delete are blocked at model level. */
class JournalEntry extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];
    protected $casts = ['entry_date' => 'date', 'reversed_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $e) {
            // only the reversed_at marker may change after posting
            if ($e->isDirty(array_diff(array_keys($e->getAttributes()), ['reversed_at', 'updated_at']))) {
                throw new \LogicException('Posted journal entries are immutable; post a reversal instead.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Posted journal entries cannot be deleted.'));
    }

    public function lines() { return $this->hasMany(JournalLine::class); }
}
