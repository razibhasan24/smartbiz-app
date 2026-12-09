<?php

namespace App\Models;

use App\Enums\DocStatus;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Purchase extends Model
{
    use BelongsToBusiness, SoftDeletes;

    protected $guarded = [];
    protected $casts = ['doc_date' => 'date', 'status' => DocStatus::class, 'approved_at' => 'datetime'];

    public function lines() { return $this->hasMany(PurchaseLine::class); }
    public function branch() { return $this->belongsTo(Branch::class); }
    public function payments() { return $this->hasMany(DocPayment::class, 'doc_id')->where('doc_type', 'purchase'); }
}
