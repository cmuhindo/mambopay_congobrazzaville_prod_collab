<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Concerns\RespondsWithRestApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminHeroSlideIndexRequest;
use App\Http\Requests\Api\V1\ReorderHeroSlidesRequest;
use App\Http\Requests\Api\V1\StoreHeroSlideRequest;
use App\Http\Requests\Api\V1\UpdateHeroSlideRequest;
use App\Http\Requests\Api\V1\UpdateHeroSliderSettingsRequest;
use App\Http\Resources\AdminHeroSlideResource;
use App\Http\Responses\RestApi;
use App\Models\HeroSlide;
use App\Support\ContainsLike;
use App\Support\HeroSlideCtaTypes;
use App\Support\HeroSliderSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

class AdminHeroSlideController extends Controller
{
    use RespondsWithRestApi;

    public function index(AdminHeroSlideIndexRequest $request): JsonResponse
    {
        $this->authorize('viewAny', HeroSlide::class);

        $query = HeroSlide::query()->with('offering');

        if ($request->validated('status')) {
            $query->where('status', $request->validated('status'));
        }
        $search = $request->validated('search');
        if (is_string($search) && $search !== '') {
            $like = ContainsLike::pattern($search);
            if ($like !== null) {
                $query->where(function ($inner) use ($like) {
                    ContainsLike::constrain($inner, ['title', 'short_description', 'cta_label'], $like);
                });
            }
        }

        return $this->restPage(
            $query,
            $request,
            AdminHeroSlideResource::class,
            'OK',
            'display_order',
            'asc'
        );
    }

    public function show(int $id): JsonResponse
    {
        $slide = HeroSlide::query()->with('offering')->find($id);
        if ($slide === null) {
            return $this->restNotFound('Hero slide not found');
        }

        $this->authorize('view', $slide);

        return $this->restItem($slide, AdminHeroSlideResource::class);
    }

    public function showSettings(): JsonResponse
    {
        $this->authorize('viewSettings', HeroSlide::class);

        return RestApi::success(HeroSliderSettings::read());
    }

    public function updateSettings(UpdateHeroSliderSettingsRequest $request): JsonResponse
    {
        $this->authorize('updateSettings', HeroSlide::class);

        $payload = $request->validated();
        $settings = HeroSliderSettings::write(
            (bool) $payload['autoplay'],
            (int) $payload['delay_seconds']
        );

        return RestApi::success($settings, 'Hero slider settings updated');
    }

    public function store(StoreHeroSlideRequest $request): JsonResponse
    {
        $this->authorize('create', HeroSlide::class);

        $payload = $this->attributesFrom($request->validated());
        if ($request->hasFile('image')) {
            $payload['image_path'] = $request->file('image')->store('hero-slides', 'public');
        }

        $slide = HeroSlide::create($payload);

        return $this->restItem(
            $slide->load('offering'),
            AdminHeroSlideResource::class,
            'Hero slide created',
            201
        );
    }

    public function update(UpdateHeroSlideRequest $request, int $id): JsonResponse
    {
        $slide = HeroSlide::query()->find($id);
        if ($slide === null) {
            return $this->restNotFound('Hero slide not found');
        }

        $this->authorize('update', $slide);

        $payload = $this->attributesFrom($request->validated());
        $previousPath = $slide->image_path;
        $replaceImage = $request->hasFile('image');
        $clearImage = ! $replaceImage && $request->boolean('remove_image');

        if ($replaceImage) {
            $payload['image_path'] = $request->file('image')->store('hero-slides', 'public');
        } elseif ($clearImage) {
            $payload['image_path'] = null;
        }

        $slide->update($payload);

        if (($replaceImage || $clearImage) && $previousPath) {
            Storage::disk('public')->delete($previousPath);
        }

        return $this->restItem(
            $slide->fresh()->load('offering'),
            AdminHeroSlideResource::class,
            'Hero slide updated'
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $slide = HeroSlide::query()->find($id);
        if ($slide === null) {
            return $this->restNotFound('Hero slide not found');
        }

        $this->authorize('delete', $slide);
        if ($slide->image_path) {
            Storage::disk('public')->delete($slide->image_path);
        }
        $slide->delete();

        return $this->restMessage('Hero slide deleted');
    }

    public function reorder(ReorderHeroSlidesRequest $request): JsonResponse
    {
        $this->authorize('reorder', HeroSlide::class);

        $ids = array_values(array_map('intval', $request->validated('ids')));
        $slides = HeroSlide::query()->whereIn('id', $ids)->get()->keyBy('id');
        if ($slides->count() !== count($ids)) {
            return $this->restNotFound('Hero slide not found');
        }

        foreach ($ids as $order => $id) {
            $slide = $slides->get($id);
            $this->authorize('update', $slide);
            $slide->update(['display_order' => $order]);
        }

        $ordered = HeroSlide::query()
            ->with('offering')
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        return \App\Http\Responses\RestApi::success(
            AdminHeroSlideResource::collection($ordered)->resolve($request),
            'Hero slides reordered'
        );
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributesFrom(array $validated): array
    {
        unset($validated['image'], $validated['remove_image']);

        if (! array_key_exists('display_order', $validated) || $validated['display_order'] === null) {
            $validated['display_order'] = 0;
        }
        if (! array_key_exists('status', $validated) || $validated['status'] === null) {
            $validated['status'] = HeroSlide::STATUS_DRAFT;
        }
        if (! HeroSlideCtaTypes::requiresOffering($validated['cta_type'] ?? null)) {
            $validated['customer_offering_id'] = null;
        }

        return $validated;
    }
}
