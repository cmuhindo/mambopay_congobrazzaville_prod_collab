<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Api\Concerns\RespondsWithRestApi;
use App\Http\Controllers\Controller;
use App\Http\Resources\HeroSlideResource;
use App\Http\Responses\RestApi;
use App\Support\HeroSlideVisibility;
use App\Support\HeroSliderSettings;
use Illuminate\Http\JsonResponse;

/**
 * Customer Home hero carousel. GET only.
 */
class CustomerHeroSlideController extends Controller
{
    use RespondsWithRestApi;

    public function index(): JsonResponse
    {
        $slides = HeroSlideVisibility::customerQuery()
            ->get()
            ->filter(fn ($slide) => HeroSlideVisibility::isVisibleToCustomer($slide))
            ->values();

        return RestApi::success(
            HeroSlideResource::collection($slides)->resolve(request()),
            'OK',
            200,
            HeroSliderSettings::read()
        );
    }
}
