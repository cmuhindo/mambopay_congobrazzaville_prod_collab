<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Concerns\RespondsWithRestApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminCustomerOfferingIndexRequest;
use App\Http\Requests\Api\V1\StoreCustomerOfferingRequest;
use App\Http\Requests\Api\V1\UpdateCustomerOfferingRequest;
use App\Http\Resources\AdminCustomerOfferingResource;
use App\Models\CustomerOffering;
use App\Support\ContainsLike;
use App\Support\CustomerOfferingKinds;
use App\Support\PermissionRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

class AdminCustomerOfferingController extends Controller
{
    use RespondsWithRestApi;

    public function index(AdminCustomerOfferingIndexRequest $request): JsonResponse
    {
        $this->authorize('viewAny', CustomerOffering::class);

        $user = $request->user();
        $kind = $request->validated('kind');
        if (is_string($kind) && $kind !== '') {
            if (! PermissionRegistry::has($user, CustomerOfferingKinds::viewCapability($kind))) {
                abort(403, 'Forbidden');
            }
        }

        $query = CustomerOffering::query()->with(['category', 'merchant', 'outlet', 'validity']);

        $allowedKinds = [];
        foreach (CustomerOfferingKinds::ALL as $candidate) {
            if (PermissionRegistry::has($user, CustomerOfferingKinds::viewCapability($candidate))) {
                $allowedKinds[] = $candidate;
            }
        }
        if ($allowedKinds === []) {
            abort(403, 'Forbidden');
        }
        $query->whereIn('kind', $allowedKinds);
        if (is_string($kind) && $kind !== '') {
            $query->where('kind', $kind);
        }

        if ($request->validated('status')) {
            $query->where('status', $request->validated('status'));
        }
        if ($request->validated('category_id')) {
            $query->where('category_id', (int) $request->validated('category_id'));
        }
        if ($request->validated('merchant_id')) {
            $query->where('merchant_id', (int) $request->validated('merchant_id'));
        }
        if ($request->has('featured') && $request->validated('featured') !== null) {
            $query->where('featured', $request->boolean('featured'));
        }
        $search = $request->validated('search');
        if (is_string($search) && $search !== '') {
            $like = ContainsLike::pattern($search);
            if ($like !== null) {
                $query->where(function ($inner) use ($like) {
                    ContainsLike::constrain($inner, ['title', 'short_description'], $like);
                });
            }
        }

        return $this->restPage(
            $query,
            $request,
            AdminCustomerOfferingResource::class,
            'OK',
            'display_order',
            'asc'
        );
    }

    public function show(int $id): JsonResponse
    {
        $offering = CustomerOffering::query()->with(['category', 'merchant', 'outlet', 'validity'])->find($id);
        if ($offering === null) {
            return $this->restNotFound('Offering not found');
        }

        $this->authorize('view', $offering);

        return $this->restItem($offering, AdminCustomerOfferingResource::class);
    }

    public function store(StoreCustomerOfferingRequest $request): JsonResponse
    {
        $this->authorize('create', CustomerOffering::class);
        $kind = (string) $request->validated('kind');
        if (! PermissionRegistry::has($request->user(), CustomerOfferingKinds::createCapability($kind))) {
            abort(403, 'Forbidden');
        }

        $payload = $this->attributesFrom($request->validated());
        if ($request->hasFile('image')) {
            $payload['image_path'] = $request->file('image')->store('offerings', 'public');
        }

        $offering = CustomerOffering::create($payload);

        return $this->restItem(
            $offering->load(['category', 'merchant', 'outlet', 'validity']),
            AdminCustomerOfferingResource::class,
            'Offering created',
            201
        );
    }

    public function update(UpdateCustomerOfferingRequest $request, int $id): JsonResponse
    {
        $offering = CustomerOffering::query()->find($id);
        if ($offering === null) {
            return $this->restNotFound('Offering not found');
        }

        $this->authorize('update', $offering);
        $kind = (string) $request->validated('kind');
        if (! PermissionRegistry::has($request->user(), CustomerOfferingKinds::updateCapability($kind))) {
            abort(403, 'Forbidden');
        }

        $payload = $this->attributesFrom($request->validated());
        $previousPath = $offering->image_path;
        $storedPath = null;
        $replaceImage = $request->hasFile('image');
        $clearImage = ! $replaceImage && $request->boolean('remove_image');

        if ($replaceImage) {
            $storedPath = $request->file('image')->store('offerings', 'public');
            $payload['image_path'] = $storedPath;
        } elseif ($clearImage) {
            $payload['image_path'] = null;
        }

        $offering->update($payload);

        if (($replaceImage || $clearImage) && $previousPath) {
            Storage::disk('public')->delete($previousPath);
        }

        return $this->restItem(
            $offering->fresh()->load(['category', 'merchant', 'outlet', 'validity']),
            AdminCustomerOfferingResource::class,
            'Offering updated'
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $offering = CustomerOffering::query()->find($id);
        if ($offering === null) {
            return $this->restNotFound('Offering not found');
        }

        $this->authorize('delete', $offering);
        if ($offering->image_path) {
            Storage::disk('public')->delete($offering->image_path);
        }
        $offering->delete();

        return $this->restMessage('Offering deleted');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributesFrom(array $validated): array
    {
        unset($validated['image'], $validated['remove_image']);

        foreach (['category_id', 'merchant_id', 'outlet_id', 'validity_id', 'voucher_id'] as $fk) {
            if (! array_key_exists($fk, $validated) || $validated[$fk] === '' || $validated[$fk] === 0) {
                $validated[$fk] = null;
            }
        }

        if (! array_key_exists('display_order', $validated) || $validated['display_order'] === null) {
            $validated['display_order'] = 0;
        }
        if (! array_key_exists('featured', $validated) || $validated['featured'] === null) {
            $validated['featured'] = false;
        }
        if (! array_key_exists('status', $validated) || $validated['status'] === null) {
            $validated['status'] = CustomerOffering::STATUS_DRAFT;
        }

        return $validated;
    }
}
