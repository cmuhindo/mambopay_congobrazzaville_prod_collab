<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\CustomerVoucherCategory;
use App\Models\CustomerVoucherTopup;

class CustomerVoucher extends Model
{
    public const PERSONAL_MESSAGE_MAX = 500;
    use HasFactory;

    protected $fillable = [
    'customer_name',
    'receiver_msisdn',
    'voucher_name',
    'voucher_id',
    'voucher_code',
    'amount',
    'status',
    'current_state',
    'session_identifier',
    'journey_identifier',
    'sender_msisdn',
    'coupon_name',
    'payment_method',
    'payment_provider',
    'external_txn_id',
    'transaction_status',
    'voucher_expiry_date',
    'last_reminder_sent_at',
    'merchant_name',
    'merchant_id', 
    'status_message',
    'locked_merchant_id',
    'merchant_locked',
    'total_fees',
    'commission_fees',
    'wallet_collection_fees',
    'wallet_payout_fees',
    'create_voucher_sender_sms',
    'create_voucher_receiver_sms',
    'voucher_expiry_refund_sms',
    'voucher_expiry_reminder_sms',
    'voucher_type',
    'initial_amount',
    'topup_total_amount',
    'topup_count',
    'last_topup_at',
    'balance_version',
    'custom_message',
    'schedule_enabled',
    'scheduled_for',
    'activated_at',
    'availability_status',
];



    protected $casts = [
        'amount' => 'decimal:2',
        'initial_amount' => 'decimal:2',
        'topup_total_amount' => 'decimal:2',
        'last_topup_at' => 'datetime',
        'balance_version' => 'integer',
        'schedule_enabled' => 'boolean',
        'scheduled_for' => 'datetime',
        'activated_at' => 'datetime',
    ];

    public function displayedPersonalMessage(): ?string
    {
        $message = trim((string) ($this->custom_message ?? ""));
        return $message === "" ? null : $message;
    }

    public function categories()
    {
        return $this->hasMany(CustomerVoucherCategory::class, 'customer_voucher_id');
    }

    public function topups()
    {
        return $this->hasMany(CustomerVoucherTopup::class, 'customer_voucher_id');
    }

}
