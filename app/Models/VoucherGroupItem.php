<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoucherGroupItem extends Model
{
    protected $table = 'voucher_group_items';

    protected $fillable = [
        'voucher_group_id',
        'voucher_id',
    ];

    public $timestamps = false;

    public function group()
    {
        return $this->belongsTo(VoucherGroup::class, 'voucher_group_id');
    }
}