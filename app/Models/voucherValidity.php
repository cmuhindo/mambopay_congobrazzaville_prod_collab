<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class voucherValidity extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';
    use HasFactory;

    protected $fillable = [
        'validity_name',            
        'no_of_days',
        'status',
    ];
}
