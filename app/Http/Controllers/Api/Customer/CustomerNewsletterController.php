<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Customer\SubscribeNewsletterRequest;
use App\Http\Responses\RestApi;
use App\Models\Customer;
use App\Models\NewsletterSubscriber;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Authenticated customer newsletter subscribe. Email is unique.
 */
class CustomerNewsletterController extends Controller
{
    public function subscribe(SubscribeNewsletterRequest $request): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $email = (string) $request->validated('email');

        $existing = NewsletterSubscriber::query()->where('email', $email)->first();
        if ($existing !== null) {
            return $this->alreadySubscribed();
        }

        try {
            $subscriber = NewsletterSubscriber::query()->create([
                'email' => $email,
                'customer_id' => $customer->id,
                'status' => NewsletterSubscriber::STATUS_SUBSCRIBED,
                'unsubscribe_token' => NewsletterSubscriber::newUnsubscribeToken(),
                'subscribed_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                return $this->alreadySubscribed();
            }

            throw $exception;
        }

        return RestApi::success([
            'id' => $subscriber->id,
            'email' => $subscriber->email,
            'status' => $subscriber->status,
            'subscribed_at' => optional($subscriber->subscribed_at)?->toIso8601String(),
        ], "You're subscribed! We'll keep you updated with MamboPay news and Good Deals.", 201);
    }

    private function alreadySubscribed(): JsonResponse
    {
        return RestApi::error(
            'This email is already subscribed.',
            409,
            'ALREADY_SUBSCRIBED'
        );
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');

        return $sqlState === '23000' || $sqlState === '23505';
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
