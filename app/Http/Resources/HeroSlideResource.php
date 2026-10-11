<?php

namespace App\Http\Resources;

use App\Models\HeroSlide;
use App\Support\HeroSlideCtaTypes;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer-safe hero slide. No admin status, paths, or audit fields.
 */
class HeroSlideResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var HeroSlide $slide */
        $slide = $this->resource;
        $ctaType = (string) $slide->cta_type;
        $offeringId = HeroSlideCtaTypes::requiresOffering($ctaType)
            ? $slide->customer_offering_id
            : null;

        return [
            'id' => $slide->id,
            'title' => $slide->title,
            'short_description' => $slide->short_description,
            'cta_label' => $slide->cta_label,
            'cta_type' => $ctaType,
            'customer_offering_id' => $offeringId,
            'offering_kind' => $offeringId ? $slide->offering?->kind : null,
            'image_url' => $slide->imageUrl(),
            'display_order' => (int) $slide->display_order,
        ];
    }
}
