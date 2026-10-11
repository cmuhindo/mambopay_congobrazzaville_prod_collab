<?php

namespace App\Http\Resources;

use App\Models\HeroSlide;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminHeroSlideResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var HeroSlide $slide */
        $slide = $this->resource;

        return [
            'id' => $slide->id,
            'title' => $slide->title,
            'short_description' => $slide->short_description,
            'cta_label' => $slide->cta_label,
            'cta_type' => $slide->cta_type,
            'customer_offering_id' => $slide->customer_offering_id,
            'offering_title' => $slide->offering?->title,
            'image_url' => $slide->imageUrl(),
            'display_order' => (int) $slide->display_order,
            'status' => $slide->status,
            'publication_state' => $slide->publicationState(),
            'starts_at' => optional($slide->starts_at)?->toIso8601String(),
            'ends_at' => optional($slide->ends_at)?->toIso8601String(),
            'updated_at' => optional($slide->updated_at)?->toIso8601String(),
        ];
    }
}
