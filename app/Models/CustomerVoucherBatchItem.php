<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerVoucherBatchItem extends Model
{
    protected $fillable = ['batch_id', 'recipient_msisdn', 'state', 'customer_voucher_id'];
    public function batch(): BelongsTo { return $this->belongsTo(CustomerVoucherBatch::class, 'batch_id'); }
    public function voucher(): BelongsTo { return $this->belongsTo(CustomerVoucher::class, 'customer_voucher_id'); }
}
