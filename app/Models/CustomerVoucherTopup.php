<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerVoucherTopup extends Model
{
    protected $fillable = [
        'customer_voucher_id',
        'topup_reference',
        'amount',
        'previous_amount',
        'new_amount',
        'currency',
        'status',
        'payment_method',
        'payment_provider',
        'payer_msisdn',
        'external_txn_id',
        'failure_reason',
        'session_identifier',
        'journey_identifier',
        'completed_at',
        'airtel_poll_count',
        'sms_status',
        'sms_accepted_at',
        'sms_error',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'previous_amount' => 'decimal:2',
        'new_amount' => 'decimal:2',
        'completed_at' => 'datetime',
        'sms_accepted_at' => 'datetime',
        'airtel_poll_count' => 'integer',
    ];

    public function voucher()
    {
        return $this->belongsTo(CustomerVoucher::class, 'customer_voucher_id');
    }
}
