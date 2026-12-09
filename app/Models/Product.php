<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use BelongsToBusiness, SoftDeletes;

    protected $guarded = [];
    protected $casts = ['tracks_stock' => 'bool', 'service_default' => 'bool', 'is_active' => 'bool'];

    public function variations() { return $this->hasMany(Variation::class); }
    public function unit() { return $this->belongsTo(Unit::class); }
}
