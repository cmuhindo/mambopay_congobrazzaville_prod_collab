<?php

namespace App\Models;

use App\Support\Msisdn;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CustomerBill extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_id', 'owner_msisdn', 'biller_name', 'bill_category',
        'account_reference', 'amount', 'currency', 'due_date',
        'recurrence_frequency', 'recurrence_interval', 'next_due_date',
        'payment_mode', 'reminder_mode', 'scheduled_payment_at',
        'timezone', 'momo_provider', 'status', 'last_paid_at',
        'is_active', 'notes', 'metadata',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'due_date' => 'datetime',
        'next_due_date' => 'datetime',
        'scheduled_payment_at' => 'datetime',
        'last_paid_at' => 'datetime',
        'is_active' => 'boolean',
        'metadata' => 'array',
    ];

    public function paymentSchedules()
    {
        return $this->hasMany(CustomerPaymentSchedule::class, 'bill_id');
    }

    public function paymentAttempts()
    {
        return $this->hasMany(CustomerPaymentAttempt::class, 'bill_id');
    }

    public function setOwnerMsisdnAttribute(?string $value): void
    {
        $this->attributes['owner_msisdn'] = Msisdn::nullable($value);
    }

}
