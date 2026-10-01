<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerPaymentReminder extends Model
{
    use HasFactory;

    protected $table = 'customer_payment_reminders';

    protected $fillable = [
        'customer_id',
        'recipient_msisdn',
        'bill_id',
        'invoice_id',
        'channel',
        'due_at',
        'status',
        'sent_at',
        'failure_reason',
    ];

    protected $casts = [
        'due_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class, 'invoice_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(CustomerBill::class, 'bill_id');
    }

}