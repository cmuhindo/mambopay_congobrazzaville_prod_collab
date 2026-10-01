<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerVoucherCategory extends Model
{
    protected $fillable = [
        'customer_voucher_id',
        'category_id',
        'category_name',
        'merchant_id',
        'merchant_name',
    ];

    public function voucher()
    {
        return $this->belongsTo(CustomerVoucher::class, 'customer_voucher_id');
    }

    public function category()
    {
        return $this->belongsTo(VoucherCategory::class, 'category_id');
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class, 'merchant_id');
    }
}