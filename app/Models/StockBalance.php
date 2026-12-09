<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class StockBalance extends Model
{
    use BelongsToBusiness;

    protected $guarded = [];
    protected $casts = ['qty' => 'float', 'avg_cost' => 'float'];
}
