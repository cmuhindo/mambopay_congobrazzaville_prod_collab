<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AgentPayout extends Model
{
    use HasFactory;

    protected $fillable = [
        'merchant_name',
        'merchant_id',
        'agent_name',
        'agent_msisdn',
        'txn_id',
        'status',
        'amount',
        'transaction_fees',
        'total_payout_amount',
    ];
}
