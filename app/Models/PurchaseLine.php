<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseLine extends Model
{
    public $timestamps = false;
    protected $guarded = [];

    public function variation() { return $this->belongsTo(Variation::class); }
}
