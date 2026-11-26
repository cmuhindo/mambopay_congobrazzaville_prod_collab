<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerVoucherBatchSmsNotification extends Model
{
    protected $fillable = [
        'batch_id',
        'customer_voucher_id',
        'notification_key',
        'recipient_type',
        'recipient_msisdn',
        'status',
        'attempts',
        'last_error',
        'provider_message_id',
        'provider_accepted_at',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'provider_accepted_at' => 'datetime',
    ];
}
