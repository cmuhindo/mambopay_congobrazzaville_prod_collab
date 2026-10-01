<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Agent extends Model
{
    use HasFactory;

    protected $fillable = [
        'agent_name',
        'merchant_id',
        'merchant_name',
        'msisdn',
        'branch_id',
        'branch_name',
        'status',
        'agent_code',
        'fcm_token',
        'fcm_token_updated_at',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch()
    {
        return $this->belongsTo(MerchantBranch::class, 'id');
    }

    public function category()
    {
        return $this->hasOneThrough(
            VoucherCategory::class,
            Merchant::class,
            'id',          // Merchant.id
            'id',          // VoucherCategory.id
            'merchant_id', // Agent.merchant_id
            'category_id'  // Merchant.category_id
        );
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    //usage
    //$agent = Agent::find(286);
    //$category = $agent->category;

    //echo $category->category_name;  // "Sante"
    //echo $category->id;             // 5

}
