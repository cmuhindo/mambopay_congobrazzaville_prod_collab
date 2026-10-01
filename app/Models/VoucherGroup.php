<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoucherGroup extends Model
{
    protected $table = 'voucher_groups';

    protected $fillable = [
        'name',
        'amount',
    ];

    public function items()
    {
        return $this->hasMany(VoucherGroupItem::class, 'voucher_group_id');
    }
}