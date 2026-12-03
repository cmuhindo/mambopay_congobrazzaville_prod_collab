<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasFactory;

    /**
     * Never expose customer authentication credentials in serialized API responses.
     * Internal authentication code can still access the attribute directly.
     */
    protected $hidden = [
        'passcode',
    ];

    public const STATUS_ACTIVE = 'active';
    
    protected $fillable = [
        'msisdn',
        'first_name',
        'last_name',
        'gender',
        'date_of_birth',
        'registration_date',
        'user_type',
        'status',
        'passcode', 
    ];

    public function agents()
    {
        return $this->hasMany(Agent::class);
    }


    /**
     * Corporate and bulk-purchase entitlement for this customer.
     */
    public function corporateProfile(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Models\CorporateProfile::class, 'customer_id');
    }

    public function entitlement(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Models\CustomerEntitlement::class, 'customer_id');
    }

}
