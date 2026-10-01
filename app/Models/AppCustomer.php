<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AppCustomer extends Model
{
    use HasFactory;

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
        'thirdparty',
    ];

    public function agents()
    {
        return $this->hasMany(Agent::class);
    }
}