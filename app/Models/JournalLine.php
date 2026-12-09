<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JournalLine extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['debit' => 'float', 'credit' => 'float'];

    public function account() { return $this->belongsTo(Account::class); }
}
