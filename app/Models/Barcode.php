<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class Barcode extends Model
{
    use BelongsToBusiness;

    public $timestamps = false;
    protected $guarded = [];
}
