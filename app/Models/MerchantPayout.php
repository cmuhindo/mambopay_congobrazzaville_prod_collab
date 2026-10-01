<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MerchantPayout extends Model
{
    use HasFactory;

    protected $fillable = [
        'amount',
        'payment_method',
        'txn_id',
        'status',
    ];
}
