<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class voucherValidity extends Model
{
    use HasFactory;

    protected $fillable = [
        'validity_name',            
        'no_of_days',
        'status',
    ];
}
