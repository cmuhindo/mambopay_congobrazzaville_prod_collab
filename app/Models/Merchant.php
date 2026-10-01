<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Merchant extends Model
{
    use HasFactory;

    protected $fillable = [
        'merchant_name',
        'msisdn',
        'email',
        'address',
        'category_id',
        'category_name',
        'account_number',
        'status',
        'ussd_display', 
        'ussd_display_position', 
        'created_by',
        'edited_by',
        'deleted_by',
        'revived_by',
        'ranking',
        'password',
        'logo_url',
    ];

    protected $hidden = [
        'password',
    ];

    public function vouchercategory()
    {
        return $this->belongsTo(VoucherCategory::class, 'category_id');
    }
}
