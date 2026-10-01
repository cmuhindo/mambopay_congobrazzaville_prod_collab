<?php

namespace App\Models;

use App\Support\Msisdn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Illuminate\Auth\Access\AuthorizationException;

class CustomerInvoice extends Model
{
    use HasFactory;

    protected $table = 'customer_invoices';

    protected $fillable = [
        'invoice_number',
        'creator_customer_id',
        'creator_msisdn',
        'issuer_customer_id',
        'issuer_msisdn',
        'payer_customer_id',
        'payer_msisdn',
        'counterparty_name',
        'amount',
        'amount_paid',
        'currency',
        'issued_at',
        'due_date',
        'recurrence_frequency',
        'recurrence_interval',
        'next_due_date',
        'payment_mode',
        'reminder_mode',
        'scheduled_payment_at',
        'timezone',
        'status',
        'description',
        'share_token',
        'paid_at',
        'canceled_at',
        'metadata',
        'idempotency_key',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'issued_at' => 'datetime',
        'due_date' => 'datetime',
        'next_due_date' => 'datetime',
        'scheduled_payment_at' => 'datetime',
        'paid_at' => 'datetime',
        'canceled_at' => 'datetime',
        'metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $invoice): void {
            if (blank($invoice->invoice_number)) {
                $invoice->invoice_number = 'INV-' . now()->format('Ymd') . '-' . strtoupper(Str::random(8));
            }

            if (blank($invoice->share_token)) {
                $invoice->share_token = Str::random(48);
            }

            if (is_null($invoice->issued_at)) {
                $invoice->issued_at = now();
            }

            if (is_null($invoice->amount_paid)) {
                $invoice->amount_paid = 0;
            }
        });

        // This is a second line of defense. The mutators below normalize
        // assignments immediately; this hook protects bulk or unusual writes.
        static::saving(function (self $invoice): void {
            $invoice->creator_msisdn = Msisdn::nullable($invoice->creator_msisdn);
            $invoice->issuer_msisdn = Msisdn::nullable($invoice->issuer_msisdn);
            $invoice->payer_msisdn = Msisdn::nullable($invoice->payer_msisdn);
        });
    }

    public function paymentAttempts(): HasMany
    {
        return $this->hasMany(CustomerPaymentAttempt::class, 'invoice_id');
    }

    public function paymentSchedules(): HasMany
    {
        return $this->hasMany(CustomerPaymentSchedule::class, 'invoice_id');
    }

    public function reminders(): HasMany
    {
        return $this->hasMany(CustomerPaymentReminder::class, 'invoice_id');
    }

    public function setCreatorMsisdnAttribute(?string $value): void
    {
        $this->attributes['creator_msisdn'] = Msisdn::nullable($value);
    }

    public function setIssuerMsisdnAttribute(?string $value): void
    {
        $this->attributes['issuer_msisdn'] = Msisdn::nullable($value);
    }

    public function setPayerMsisdnAttribute(?string $value): void
    {
        $this->attributes['payer_msisdn'] = Msisdn::nullable($value);
    }

    /**
     * Restrict a query to invoices visible to this authenticated account.
     */
    public function scopeVisibleTo(Builder $query, string $msisdn): Builder
    {
        $canonical = Msisdn::normalize($msisdn);

        return $query->where(function (Builder $visible) use ($canonical): void {
            $visible
                ->where('issuer_msisdn', $canonical)
                ->orWhere('payer_msisdn', $canonical)
                ->orWhere('creator_msisdn', $canonical);
        });
    }

    public function scopePayableTo(Builder $query, string $msisdn): Builder
    {
        return $query->where('payer_msisdn', Msisdn::normalize($msisdn));
    }

    public function scopeReceivableBy(Builder $query, string $msisdn): Builder
    {
        $canonical = Msisdn::normalize($msisdn);

        return $query->where(function (Builder $receivable) use ($canonical): void {
            $receivable
                ->where('issuer_msisdn', $canonical)
                ->orWhere('creator_msisdn', $canonical);
        });
    }

    public function isParticipant(string $msisdn): bool
    {
        $canonical = Msisdn::normalize($msisdn);

        return in_array($canonical, [
            $this->creator_msisdn,
            $this->issuer_msisdn,
            $this->payer_msisdn,
        ], true);
    }

    /**
     * Derive the viewer's direction from stored ownership fields.
     *
     * PAYABLE means the viewer is the payer and money will leave the viewer's
     * Mobile Money wallet. RECEIVABLE means the viewer is the issuer/creator
     * and money is expected from the other party.
     */
    public function directionFor(string $msisdn): string
    {
        $canonical = Msisdn::normalize($msisdn);

        if (!$this->isParticipant($canonical)) {
            throw new AuthorizationException('You are not authorized to view this invoice.');
        }

        return $this->payer_msisdn === $canonical
            ? 'PAYABLE'
            : 'RECEIVABLE';
    }

    public function isPayableBy(string $msisdn): bool
    {
        return $this->payer_msisdn === Msisdn::normalize($msisdn);
    }

    public function isReceivableBy(string $msisdn): bool
    {
        $canonical = Msisdn::normalize($msisdn);

        return $this->issuer_msisdn === $canonical
            || $this->creator_msisdn === $canonical;
    }

    public function remainingAmount(): float
    {
        return max(0, (float) $this->amount - (float) $this->amount_paid);
    }
}