<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BulkVoucherSmsNotification extends Model
{
    protected $table = 'bulk_voucher_sms_notifications';

    protected $fillable = [
        'bulk_order_id',
        'bulk_order_item_id',
        'sender_order_key',
        'receiver_item_key',
        'customer_voucher_id',
        'recipient_type',
        'recipient_msisdn',
        'status',
        'attempts',
        'last_error',
        'provider_accepted_at',
        'provider_message_id',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'provider_accepted_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(BulkOrder::class, 'bulk_order_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(BulkOrderItem::class, 'bulk_order_item_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(CustomerVoucher::class, 'customer_voucher_id');
    }
}