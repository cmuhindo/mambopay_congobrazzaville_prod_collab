<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VoucherRefund extends Model
{
    use HasFactory;

    protected $fillable = [
        'voucher_name',
        'voucher_id',
        'voucher_code',
        'amount',
        'merchant_name',
        'merchant_id',
        'sender_name',
        'sender_msisdn',
        'txn_id',
        'ext_id',
        'status',
    ];
}
