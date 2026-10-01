<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerPaymentSchedule extends Model
{
    use HasFactory;

    protected $table = 'customer_payment_schedules';

    protected $fillable = [
        'customer_id',
        'owner_msisdn',
        'bill_id',
        'invoice_id',
        'schedule_type',
        'payment_mode',
        'reminder_mode',
        'scheduled_for',
        'next_run_at',
        'timezone',
        'status',
        'max_attempts',
        'last_run_at',
        'completed_at',
    ];

    protected $casts = [
        'scheduled_for' => 'datetime',
        'next_run_at' => 'datetime',
        'last_run_at' => 'datetime',
        'completed_at' => 'datetime',
        'max_attempts' => 'integer',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class, 'invoice_id');
    }

    public function paymentAttempts(): HasMany
    {
        return $this->hasMany(CustomerPaymentAttempt::class, 'schedule_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(CustomerBill::class, 'bill_id');
    }

}