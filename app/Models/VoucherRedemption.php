<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VoucherRedemption extends Model
{
    use HasFactory;

    protected $fillable = [
        'voucher_name',
        'voucher_id',
        'voucher_code',
        'amount',
        'merchant_name',
        'merchant_id',
        'agent_name',
        'agent_msisdn',
        'txn_id',
        'ext_id',
        'ext_tracking_id',
        'status',
        'collection_msisdn',
        'remainder_voucher_code',
        'redeemed_category_name',
    ];
}
