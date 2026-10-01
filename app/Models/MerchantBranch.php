<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MerchantBranch extends Model
{
    use HasFactory;
    protected $fillable = [
            'branch_name',
            'merchant_id',
            'collection_msisdn',            
            'branch_address',
            'branch_administrator',
            'branch_contact',
            'status',
    ];
}
