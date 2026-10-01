<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VoucherCategory extends Model
{
    use HasFactory;

    protected $fillable = [
        'category_name',
        'coupon_name',
        'status',
        'ranking',
    ];

    public function merchants()
    {
        return $this->hasMany(Merchant::class, 'category_id');
    }
}
