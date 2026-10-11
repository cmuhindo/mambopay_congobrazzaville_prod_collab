<?php

namespace App\Support;

use App\Models\CustomerOffering;
use App\Models\HeroSlide;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Customer-visible hero slides. Unpublished, scheduled, and expired rows
 * stay on the admin surface only.
 */
final class HeroSlideVisibility
{
    public static function customerQuery(): Builder
    {
        $now = Carbon::now();

        return HeroSlide::query()
            ->with('offering')
            ->where('status', HeroSlide::STATUS_ACTIVE)
            ->where(function (Builder $query) use ($now) {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function (Builder $query) use ($now) {
                $query->whereNull('ends_at')->orWhere('ends_at', '>=', $now);
            })
            ->orderBy('display_order')
            ->orderBy('id');
    }

    public static function isVisibleToCustomer(HeroSlide $slide): bool
    {
        if ((string) $slide->status !== HeroSlide::STATUS_ACTIVE) {
            return false;
        }

        $now = Carbon::now();
        if ($slide->starts_at !== null && $slide->starts_at->isFuture()) {
            return false;
        }
        if ($slide->ends_at !== null && $slide->ends_at->isPast()) {
            return false;
        }

        if ($slide->usesOfferingCta()) {
            $offeringId = (int) ($slide->customer_offering_id ?? 0);
            if ($offeringId < 1) {
                return false;
            }
            $offering = CustomerOfferingVisibility::customerQuery()
                ->whereKey($offeringId)
                ->first();

            return $offering instanceof CustomerOffering
                && CustomerOfferingVisibility::isVisibleToCustomer($offering);
        }

        return HeroSlideCtaTypes::isKnown((string) $slide->cta_type);
    }
}
