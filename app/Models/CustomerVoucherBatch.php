<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerVoucherBatch extends Model
{
    protected $fillable = ['customer_id', 'payment_attempt_id', 'idempotency_key', 'payload_hash', 'quote_token_hash', 'quote_expires_at', 'state', 'payer_provider', 'payer_msisdn', 'voucher_amount', 'voucher_validity_id', 'voucher_type', 'merchant_id', 'custom_message', 'categories', 'recipient_count', 'per_voucher_total', 'aggregate_amount', 'provider_reference'];
    protected $casts = ['categories' => 'array', 'quote_expires_at' => 'datetime', 'voucher_amount' => 'integer', 'recipient_count' => 'integer', 'per_voucher_total' => 'decimal:2', 'aggregate_amount' => 'decimal:2'];

    public function items(): HasMany { return $this->hasMany(CustomerVoucherBatchItem::class, 'batch_id'); }
    public function paymentAttempt(): BelongsTo { return $this->belongsTo(CustomerPaymentAttempt::class, 'payment_attempt_id'); }
}
