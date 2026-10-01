<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReferralMsisdn extends Model
{
    protected $table = 'referral_msisdns';

    protected $fillable = [
        'referral_id',
        'customer_id',
        'referer_msisdn',
        'referee_msisdn',
        'status',
    ];
}