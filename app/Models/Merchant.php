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

    public function logoUrl(): ?string
    {
        if (empty($this->logo_url)) {
            return null;
        }

        if (filter_var($this->logo_url, FILTER_VALIDATE_URL)) {
            return $this->logo_url;
        }

        return asset('storage/' . ltrim($this->logo_url, '/'));
    }

    public function displayCategoryName(): ?string
    {
        if (is_string($this->category_name) && trim($this->category_name) !== '') {
            return trim($this->category_name);
        }

        return $this->vouchercategory?->category_name;
    }

    public function vouchercategory()
    {
        return $this->belongsTo(VoucherCategory::class, 'category_id');
    }
}
