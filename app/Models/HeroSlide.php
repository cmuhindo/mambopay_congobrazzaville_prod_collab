<?php

namespace App\Models;

use App\Support\HeroSlideCtaTypes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class HeroSlide extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const PUBLICATION_DRAFT = 'draft';

    public const PUBLICATION_INACTIVE = 'inactive';

    public const PUBLICATION_SCHEDULED = 'scheduled';

    public const PUBLICATION_LIVE = 'live';

    public const PUBLICATION_EXPIRED = 'expired';

    protected $fillable = [
        'title',
        'short_description',
        'cta_label',
        'cta_type',
        'customer_offering_id',
        'image_path',
        'display_order',
        'status',
        'starts_at',
        'ends_at',
    ];

    protected $casts = [
        'display_order' => 'integer',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function offering(): BelongsTo
    {
        return $this->belongsTo(CustomerOffering::class, 'customer_offering_id');
    }

    public function imageUrl(): ?string
    {
        if ($this->image_path === null || $this->image_path === '') {
            return null;
        }

        return Storage::disk('public')->url($this->image_path);
    }

    public function publicationState(): string
    {
        $status = (string) $this->status;
        if ($status === self::STATUS_DRAFT) {
            return self::PUBLICATION_DRAFT;
        }
        if ($status !== self::STATUS_ACTIVE) {
            return self::PUBLICATION_INACTIVE;
        }

        $now = now();
        if ($this->starts_at !== null && $this->starts_at->isFuture()) {
            return self::PUBLICATION_SCHEDULED;
        }
        if ($this->ends_at !== null && $this->ends_at->isPast()) {
            return self::PUBLICATION_EXPIRED;
        }

        return self::PUBLICATION_LIVE;
    }

    public function usesOfferingCta(): bool
    {
        return HeroSlideCtaTypes::requiresOffering((string) $this->cta_type);
    }
}
