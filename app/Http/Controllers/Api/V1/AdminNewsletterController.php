<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Concerns\RespondsWithRestApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AdminNewsletterCampaignIndexRequest;
use App\Http\Requests\Api\V1\AdminNewsletterSubscriberIndexRequest;
use App\Http\Requests\Api\V1\SendNewsletterTestRequest;
use App\Http\Requests\Api\V1\StoreNewsletterCampaignRequest;
use App\Http\Requests\Api\V1\UpdateNewsletterCampaignRequest;
use App\Http\Resources\AdminNewsletterCampaignResource;
use App\Http\Resources\AdminNewsletterSubscriberResource;
use App\Http\Responses\RestApi;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\NewsletterCampaignService;
use App\Support\Capabilities;
use App\Support\ContainsLike;
use App\Support\PermissionRegistry;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AdminNewsletterController extends Controller
{
    use RespondsWithRestApi;

    public function __construct(private NewsletterCampaignService $campaigns)
    {
    }

    public function summary(): JsonResponse
    {
        $this->authorizeNewsletter(Capabilities::NEWSLETTER_VIEW);

        return RestApi::success($this->campaigns->summary());
    }

    public function subscribers(AdminNewsletterSubscriberIndexRequest $request): JsonResponse
    {
        $this->authorize('viewAny', NewsletterSubscriber::class);

        $query = NewsletterSubscriber::query()->with(['customer']);
        if ($request->validated('status')) {
            $query->where('status', $request->validated('status'));
        }
        $search = $request->validated('search');
        if (is_string($search) && $search !== '') {
            $like = ContainsLike::pattern($search);
            if ($like !== null) {
                ContainsLike::constrain($query, ['email'], $like);
            }
        }

        return $this->restPage(
            $query,
            $request,
            AdminNewsletterSubscriberResource::class,
            'OK',
            'id',
            'desc'
        );
    }

    public function showSubscriber(int $id): JsonResponse
    {
        $subscriber = NewsletterSubscriber::query()->with(['customer'])->find($id);
        if ($subscriber === null) {
            return $this->restNotFound('Subscriber not found');
        }
        $this->authorize('view', $subscriber);

        return $this->restItem($subscriber, AdminNewsletterSubscriberResource::class);
    }

    public function unsubscribeSubscriber(int $id): JsonResponse
    {
        $subscriber = NewsletterSubscriber::query()->find($id);
        if ($subscriber === null) {
            return $this->restNotFound('Subscriber not found');
        }
        $this->authorize('update', $subscriber);

        return $this->restItem(
            $this->campaigns->unsubscribe($subscriber, $this->actor()),
            AdminNewsletterSubscriberResource::class
        );
    }

    public function resubscribeSubscriber(int $id): JsonResponse
    {
        $subscriber = NewsletterSubscriber::query()->find($id);
        if ($subscriber === null) {
            return $this->restNotFound('Subscriber not found');
        }
        $this->authorize('update', $subscriber);

        return $this->restItem(
            $this->campaigns->resubscribe($subscriber, $this->actor()),
            AdminNewsletterSubscriberResource::class
        );
    }

    public function campaigns(AdminNewsletterCampaignIndexRequest $request): JsonResponse
    {
        $this->authorize('viewAny', NewsletterCampaign::class);

        $query = NewsletterCampaign::query();
        if ($request->validated('status')) {
            $query->where('status', $request->validated('status'));
        }
        $search = $request->validated('search');
        if (is_string($search) && $search !== '') {
            $like = ContainsLike::pattern($search);
            if ($like !== null) {
                $query->where(function ($inner) use ($like) {
                    ContainsLike::constrain($inner, ['name', 'subject'], $like);
                });
            }
        }

        return $this->restPage(
            $query,
            $request,
            AdminNewsletterCampaignResource::class,
            'OK',
            'id',
            'desc'
        );
    }

    public function showCampaign(int $id): JsonResponse
    {
        $campaign = NewsletterCampaign::query()->find($id);
        if ($campaign === null) {
            return $this->restNotFound('Campaign not found');
        }
        $this->authorize('view', $campaign);

        return $this->restItem($campaign, AdminNewsletterCampaignResource::class);
    }

    public function storeCampaign(StoreNewsletterCampaignRequest $request): JsonResponse
    {
        $this->authorize('create', NewsletterCampaign::class);
        $campaign = $this->campaigns->create($request->validated(), $this->actor());

        return $this->restItem($campaign, AdminNewsletterCampaignResource::class, 'OK', 201);
    }

    public function updateCampaign(UpdateNewsletterCampaignRequest $request, int $id): JsonResponse
    {
        return $this->mutateCampaign($id, 'update', function (NewsletterCampaign $campaign) use ($request) {
            return $this->campaigns->update($campaign, $request->validated(), $this->actor());
        }, 'Campaign updated.');
    }

    public function destroyCampaign(int $id): JsonResponse
    {
        $campaign = NewsletterCampaign::query()->find($id);
        if ($campaign === null) {
            return $this->restNotFound('Campaign not found');
        }
        $this->authorize('delete', $campaign);

        try {
            $this->campaigns->deleteDraft($campaign, $this->actor());
        } catch (HttpException $exception) {
            return RestApi::error(
                $exception->getMessage(),
                $exception->getStatusCode(),
                $this->errorCode($exception)
            );
        }

        return $this->restMessage('Campaign deleted.');
    }

    public function previewCampaign(int $id): JsonResponse
    {
        $campaign = NewsletterCampaign::query()->find($id);
        if ($campaign === null) {
            return $this->restNotFound('Campaign not found');
        }
        $this->authorize('view', $campaign);

        return RestApi::success($this->campaigns->preview($campaign));
    }

    public function testCampaign(SendNewsletterTestRequest $request, int $id): JsonResponse
    {
        return $this->mutateCampaign($id, 'send', function (NewsletterCampaign $campaign) use ($request) {
            $this->campaigns->sendTest($campaign, (string) $request->validated('email'), $this->actor());

            return $campaign;
        }, 'Test email sent.');
    }

    public function sendCampaign(int $id): JsonResponse
    {
        return $this->mutateCampaign($id, 'send', function (NewsletterCampaign $campaign) {
            return $this->campaigns->queueSend($campaign, $this->actor());
        }, 'Campaign queued.');
    }

    public function cancelCampaign(int $id): JsonResponse
    {
        return $this->mutateCampaign($id, 'update', function (NewsletterCampaign $campaign) {
            return $this->campaigns->cancel($campaign, $this->actor());
        });
    }

    /**
     * @param  callable(NewsletterCampaign): NewsletterCampaign  $action
     */
    private function mutateCampaign(int $id, string $ability, callable $action, ?string $message = null): JsonResponse
    {
        $campaign = NewsletterCampaign::query()->find($id);
        if ($campaign === null) {
            return $this->restNotFound('Campaign not found');
        }
        $this->authorize($ability, $campaign);

        try {
            $updated = $action($campaign);
        } catch (HttpException $exception) {
            return RestApi::error(
                $exception->getMessage(),
                $exception->getStatusCode(),
                $this->errorCode($exception)
            );
        }

        return $this->restItem($updated, AdminNewsletterCampaignResource::class, $message ?? 'OK');
    }

    private function errorCode(HttpException $exception): string
    {
        $message = $exception->getMessage();
        if (str_contains($message, 'No active subscribers')) {
            return 'NO_ACTIVE_SUBSCRIBERS';
        }
        if (str_contains($message, 'empty')) {
            return 'CAMPAIGN_NOT_SENDABLE';
        }
        if (str_contains($message, 'edited')) {
            return 'CAMPAIGN_NOT_EDITABLE';
        }
        if (str_contains($message, 'deleted')) {
            return 'CAMPAIGN_NOT_DELETABLE';
        }
        if ($exception->getStatusCode() === 409) {
            return 'CAMPAIGN_NOT_SENDABLE';
        }

        return 'ERROR';
    }

    private function authorizeNewsletter(string $capability): void
    {
        $user = $this->actor();
        if (! PermissionRegistry::has($user, $capability)) {
            abort(403);
        }
    }

    private function actor(): User
    {
        $user = request()->user();
        if (! $user instanceof User) {
            abort(401);
        }

        return $user;
    }
}
