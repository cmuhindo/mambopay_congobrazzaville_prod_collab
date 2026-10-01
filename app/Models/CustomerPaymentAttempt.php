<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerPaymentAttempt extends Model
{
    use HasFactory;

    protected $table = 'customer_payment_attempts';

    protected $fillable = [
        'customer_id',
        'owner_msisdn',
        'bill_id',
        'invoice_id',
        'schedule_id',
        'attempt_reference',
        'idempotency_key',
        'amount',
        'currency',
        'direction',
        'momo_provider',
        'status',
        'poll_count',
        'provider_transaction_id',
        'failure_reason',
        'provider_response',
        'requested_at',
        'completed_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'poll_count' => 'integer',
        'provider_response' => 'array',
        'requested_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

   public function bill(): BelongsTo
    {
        return $this->belongsTo(CustomerBill::class, 'bill_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class, 'invoice_id');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(CustomerPaymentSchedule::class, 'schedule_id');
    }


}