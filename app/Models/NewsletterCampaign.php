<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Newsletter campaign. Channel is email today; content is separate from delivery.
 */
class NewsletterCampaign extends Model
{
    public const CHANNEL_EMAIL = 'email';

    public const AUDIENCE_ACTIVE = 'active_subscribers';

    public const LANGUAGE_EN = 'en';

    public const LANGUAGE_FR = 'fr';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_PARTIALLY_SENT = 'partially_sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'channel',
        'name',
        'subject',
        'preview_text',
        'language',
        'heading',
        'body',
        'cta_label',
        'cta_url',
        'offering_ids',
        'audience',
        'status',
        'scheduled_at',
        'sent_at',
        'recipient_count',
        'queued_count',
        'sent_count',
        'failed_count',
        'created_by',
    ];

    protected $casts = [
        'offering_ids' => 'array',
        'scheduled_at' => 'datetime',
        'sent_at' => 'datetime',
        'recipient_count' => 'integer',
        'queued_count' => 'integer',
        'sent_count' => 'integer',
        'failed_count' => 'integer',
        'created_by' => 'integer',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(NewsletterCampaignRecipient::class, 'campaign_id');
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isDeletable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isCancellable(): bool
    {
        return in_array($this->status, [
            self::STATUS_DRAFT,
            self::STATUS_QUEUED,
            self::STATUS_SENDING,
        ], true);
    }

    /**
     * @return list<int>
     */
    public function offeringIdList(): array
    {
        $ids = $this->offering_ids;
        if (! is_array($ids)) {
            return [];
        }

        $unique = [];
        foreach ($ids as $id) {
            $value = (int) $id;
            if ($value > 0) {
                $unique[$value] = true;
            }
        }

        return array_keys($unique);
    }
}
