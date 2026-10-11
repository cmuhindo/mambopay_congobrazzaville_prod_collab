<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Api\Concerns\RespondsWithRestApi;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerNotificationResource;
use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Support\CatalogueSearch;
use App\Support\CustomerNotificationAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Authenticated customer inbox. Ownership is the Sanctum customer identity.
 * Query parameters never override the owner.
 */
class CustomerNotificationController extends Controller
{
    use RespondsWithRestApi;

    public function index(Request $request): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);

        $query = CustomerNotificationAuthorizer::constrainToOwner(
            CustomerNotification::query(),
            $customer
        );

        $term = CatalogueSearch::term($request);
        if ($term !== null) {
            $query->matchingSearch($term);
        }

        return $this->restPage(
            $query,
            $request,
            CustomerNotificationResource::class,
            'OK',
            'created_at',
            'desc'
        );
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);

        $count = CustomerNotificationAuthorizer::constrainToOwner(
            CustomerNotification::query(),
            $customer
        )->whereNull('read_at')->count();

        return RestApi::success(['unread_count' => $count]);
    }

    /**
     * Immediate owner-scoped inbox head. Never waits on a PHP worker.
     *
     * Flutter polls this while the customer session is active. Query
     * parameters cannot select another customer.
     */
    public function sync(Request $request): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $afterId = max(0, (int) $request->query('after_id', 0));

        $base = CustomerNotificationAuthorizer::constrainToOwner(
            CustomerNotification::query(),
            $customer
        );

        $unread = (clone $base)->whereNull('read_at')->count();
        $latestId = (int) ((clone $base)->max('id') ?? 0);

        $items = [];
        if ($afterId > 0 && $latestId > $afterId) {
            $items = (clone $base)
                ->where('id', '>', $afterId)
                ->orderBy('id')
                ->limit(20)
                ->get();
        }

        return RestApi::success([
            'unread_count' => $unread,
            'latest_id' => $latestId,
            'changed' => $latestId > $afterId,
            'items' => CustomerNotificationResource::collection($items)->resolve(),
        ]);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);

        $notification = CustomerNotificationAuthorizer::constrainToOwner(
            CustomerNotification::query(),
            $customer
        )->whereKey($id)->first();

        if (! $notification) {
            return $this->restNotFound('Notification not found');
        }

        return $this->restItem($notification, CustomerNotificationResource::class);
    }

    public function markRead(Request $request, $id): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);

        $notification = CustomerNotificationAuthorizer::constrainToOwner(
            CustomerNotification::query(),
            $customer
        )->whereKey($id)->first();

        if (! $notification) {
            return $this->restNotFound('Notification not found');
        }

        if ($notification->read_at === null) {
            $notification->update(['read_at' => now()]);
            $notification = $notification->fresh();
        }

        return $this->restItem($notification, CustomerNotificationResource::class);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);

        $updated = CustomerNotificationAuthorizer::constrainToOwner(
            CustomerNotification::query(),
            $customer
        )->whereNull('read_at')->update(['read_at' => now()]);

        return RestApi::success(['updated' => $updated]);
    }

    private function authenticatedCustomer(Request $request): Customer
    {
        $identity = $request->user();

        if (! $identity instanceof Customer) {
            abort(401);
        }

        return $identity;
    }
}
