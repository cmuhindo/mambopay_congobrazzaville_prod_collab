<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Concerns\RespondsWithRestApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminPopularMerchantIndexRequest;
use App\Http\Requests\Api\V1\ReorderPopularMerchantsRequest;
use App\Http\Requests\Api\V1\StorePopularMerchantRequest;
use App\Http\Requests\Api\V1\UpdatePopularMerchantRequest;
use App\Http\Resources\AdminPopularMerchantResource;
use App\Http\Responses\RestApi;
use App\Models\PopularMerchant;
use App\Support\ContainsLike;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class AdminPopularMerchantController extends Controller
{
    use RespondsWithRestApi;

    public function index(AdminPopularMerchantIndexRequest $request): JsonResponse
    {
        $this->authorize('viewAny', PopularMerchant::class);

        $query = PopularMerchant::query()->with(['merchant']);

        if ($request->validated('status')) {
            $query->where('status', $request->validated('status'));
        }
        $search = $request->validated('search');
        if (is_string($search) && $search !== '') {
            $like = ContainsLike::pattern($search);
            if ($like !== null) {
                $query->whereHas('merchant', function ($inner) use ($like) {
                    ContainsLike::constrain($inner, ['merchant_name', 'category_name'], $like);
                });
            }
        }

        return $this->restPage(
            $query,
            $request,
            AdminPopularMerchantResource::class,
            'OK',
            'display_order',
            'asc'
        );
    }

    public function show(int $id): JsonResponse
    {
        $entry = PopularMerchant::query()->with(['merchant'])->find($id);
        if ($entry === null) {
            return $this->restNotFound('Popular merchant not found');
        }

        $this->authorize('view', $entry);

        return $this->restItem($entry, AdminPopularMerchantResource::class);
    }

    public function store(StorePopularMerchantRequest $request): JsonResponse
    {
        $this->authorize('create', PopularMerchant::class);

        $ids = $request->merchantIds();
        $status = $request->validated('status') ?? PopularMerchant::STATUS_ACTIVE;
        $startsAt = $request->validated('starts_at');
        $endsAt = $request->validated('ends_at');

        $created = DB::transaction(function () use ($ids, $status, $startsAt, $endsAt) {
            $next = PopularMerchant::query()->max('display_order');
            $next = $next === null ? -1 : (int) $next;
            $rows = [];
            foreach ($ids as $merchantId) {
                $next++;
                $rows[] = PopularMerchant::create([
                    'merchant_id' => $merchantId,
                    'display_order' => $next,
                    'status' => $status,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                ]);
            }

            return $rows;
        });

        $loaded = PopularMerchant::query()
            ->with(['merchant'])
            ->whereIn('id', array_map(fn ($row) => $row->id, $created))
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        return RestApi::success(
            AdminPopularMerchantResource::collection($loaded)->resolve($request),
            count($loaded) === 1 ? 'Popular merchant added' : 'Popular merchants added',
            201
        );
    }

    public function update(UpdatePopularMerchantRequest $request, int $id): JsonResponse
    {
        $entry = PopularMerchant::query()->find($id);
        if ($entry === null) {
            return $this->restNotFound('Popular merchant not found');
        }

        $this->authorize('update', $entry);

        $payload = ['status' => $request->validated('status')];
        if ($request->exists('starts_at')) {
            $payload['starts_at'] = $request->validated('starts_at');
        }
        if ($request->exists('ends_at')) {
            $payload['ends_at'] = $request->validated('ends_at');
        }

        $entry->update($payload);

        return $this->restItem(
            $entry->fresh()->load('merchant'),
            AdminPopularMerchantResource::class,
            'Popular merchant updated'
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $entry = PopularMerchant::query()->find($id);
        if ($entry === null) {
            return $this->restNotFound('Popular merchant not found');
        }

        $this->authorize('delete', $entry);
        $entry->delete();

        return $this->restMessage('Popular merchant removed');
    }

    public function reorder(ReorderPopularMerchantsRequest $request): JsonResponse
    {
        $this->authorize('reorder', PopularMerchant::class);

        $ids = array_values(array_map('intval', $request->validated('ids')));
        $entries = PopularMerchant::query()->whereIn('id', $ids)->get()->keyBy('id');
        if ($entries->count() !== count($ids)) {
            return $this->restNotFound('Popular merchant not found');
        }

        foreach ($ids as $order => $id) {
            $entry = $entries->get($id);
            $this->authorize('update', $entry);
            $entry->update(['display_order' => $order]);
        }

        $ordered = PopularMerchant::query()
            ->with(['merchant'])
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        return RestApi::success(
            AdminPopularMerchantResource::collection($ordered)->resolve($request),
            'Popular merchants reordered'
        );
    }
}
