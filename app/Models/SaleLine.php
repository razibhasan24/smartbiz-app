<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleLine extends Model
{
    public $timestamps = false;
    protected $guarded = [];

    public function variation() { return $this->belongsTo(Variation::class); }
}
