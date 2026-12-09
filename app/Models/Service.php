<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class Service extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];
    protected $casts = ['starts_on' => 'date', 'expires_on' => 'date'];

    public function detail() { return $this->hasOne(ServiceDetail::class); }
    public function histories() { return $this->hasMany(ServiceHistory::class); }
    public function reminders() { return $this->hasMany(ServiceReminder::class); }
    public function sale() { return $this->belongsTo(Sale::class); }
    public function customer() { return $this->belongsTo(Customer::class); }

    public function scopeExpiringWithin($q, int $days)
    {
        return $q->where('status', 'active')->whereBetween('expires_on', [today(), today()->addDays($days)]);
    }
}
