<?php

namespace App\Services;

use App\Jobs\DispatchNewsletterCampaignJob;
use App\Jobs\SendNewsletterEmailJob;
use App\Mail\NewsletterCampaignMail;
use App\Models\CustomerOffering;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterCampaignRecipient;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Support\CustomerOfferingKinds;
use App\Support\NewsletterCampaignRenderer;
use App\Support\NewsletterContentSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Campaign lifecycle. Flutter never selects recipients or marks delivery.
 */
class NewsletterCampaignService
{
    public function __construct(private NewsletterCampaignRenderer $renderer)
    {
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(array $payload, User $actor): NewsletterCampaign
    {
        $campaign = NewsletterCampaign::query()->create($this->normalized($payload, [
            'channel' => NewsletterCampaign::CHANNEL_EMAIL,
            'status' => NewsletterCampaign::STATUS_DRAFT,
            'audience' => NewsletterCampaign::AUDIENCE_ACTIVE,
            'created_by' => $actor->id,
        ]));

        Log::info('Newsletter campaign created', [
            'campaign_id' => $campaign->id,
            'actor_id' => $actor->id,
        ]);

        return $campaign;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(NewsletterCampaign $campaign, array $payload, User $actor): NewsletterCampaign
    {
        if (! $campaign->isEditable()) {
            throw new HttpException(409, 'Only draft campaigns can be edited.');
        }

        $campaign->fill($this->normalized($payload));
        $campaign->save();

        Log::info('Newsletter campaign updated', [
            'campaign_id' => $campaign->id,
            'actor_id' => $actor->id,
        ]);

        return $campaign->refresh();
    }

    public function deleteDraft(NewsletterCampaign $campaign, User $actor): void
    {
        if (! $campaign->isDeletable()) {
            throw new HttpException(409, 'Only draft campaigns can be deleted.');
        }

        $id = $campaign->id;
        $campaign->delete();

        Log::info('Newsletter campaign deleted', [
            'campaign_id' => $id,
            'actor_id' => $actor->id,
        ]);
    }

    public function activeSubscriberCount(): int
    {
        return NewsletterSubscriber::query()->active()->count();
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'total_subscribers' => NewsletterSubscriber::query()->count(),
            'active_subscribers' => $this->activeSubscriberCount(),
            'unsubscribed' => NewsletterSubscriber::query()
                ->where('status', NewsletterSubscriber::STATUS_UNSUBSCRIBED)
                ->count(),
            'campaigns_sent' => NewsletterCampaign::query()
                ->whereIn('status', [
                    NewsletterCampaign::STATUS_SENT,
                    NewsletterCampaign::STATUS_PARTIALLY_SENT,
                ])
                ->count(),
        ];
    }

    public function queueSend(NewsletterCampaign $campaign, User $actor): NewsletterCampaign
    {
        $this->assertSendable($campaign);

        $count = $this->activeSubscriberCount();
        if ($count < 1) {
            throw new HttpException(422, 'No active subscribers.');
        }

        $campaign->status = NewsletterCampaign::STATUS_QUEUED;
        $campaign->recipient_count = $count;
        $campaign->queued_count = $count;
        $campaign->sent_count = 0;
        $campaign->failed_count = 0;
        $campaign->save();

        DispatchNewsletterCampaignJob::dispatch($campaign->id);

        Log::info('Newsletter campaign queued', [
            'campaign_id' => $campaign->id,
            'actor_id' => $actor->id,
            'recipient_count' => $count,
        ]);

        return $campaign->refresh();
    }

    public function dispatchQueued(NewsletterCampaign $campaign): void
    {
        if ($campaign->status !== NewsletterCampaign::STATUS_QUEUED) {
            return;
        }

        $subscribers = NewsletterSubscriber::query()->active()->orderBy('id')->get();
        $seen = [];
        foreach ($subscribers as $subscriber) {
            $email = strtolower((string) $subscriber->email);
            if (isset($seen[$email]) || $email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $seen[$email] = true;
            $recipient = NewsletterCampaignRecipient::query()->firstOrCreate(
                [
                    'campaign_id' => $campaign->id,
                    'subscriber_id' => $subscriber->id,
                ],
                [
                    'email' => $email,
                    'status' => NewsletterCampaignRecipient::STATUS_QUEUED,
                ]
            );
            if ($recipient->status === NewsletterCampaignRecipient::STATUS_QUEUED) {
                SendNewsletterEmailJob::dispatch($recipient->id);
            }
        }

        $queued = NewsletterCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', NewsletterCampaignRecipient::STATUS_QUEUED)
            ->count();

        $campaign->recipient_count = NewsletterCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->count();
        $campaign->queued_count = $queued;

        if ($campaign->recipient_count === 0) {
            $campaign->status = NewsletterCampaign::STATUS_FAILED;
            $campaign->save();

            return;
        }

        if ($queued > 0) {
            $campaign->status = NewsletterCampaign::STATUS_SENDING;
            $campaign->save();

            return;
        }

        $this->refreshCounts($campaign);
    }

    public function deliverRecipient(NewsletterCampaignRecipient $recipient): void
    {
        $recipient->refresh();
        if ($recipient->status !== NewsletterCampaignRecipient::STATUS_QUEUED) {
            return;
        }

        $campaign = $recipient->campaign;
        $subscriber = $recipient->subscriber;
        if (! $campaign instanceof NewsletterCampaign || ! $subscriber instanceof NewsletterSubscriber) {
            $this->markRecipient($recipient, NewsletterCampaignRecipient::STATUS_FAILED, 'DELIVERY_FAILED');

            return;
        }

        if (! $subscriber->isSubscribed()) {
            $this->markRecipient($recipient, NewsletterCampaignRecipient::STATUS_CANCELLED, null);

            return;
        }

        $html = $this->renderer->html(
            $campaign,
            $this->renderer->dealsFor($campaign->offeringIdList()),
            $this->renderer->unsubscribeUrl($subscriber)
        );

        try {
            Mail::to($recipient->email)->send(new NewsletterCampaignMail($campaign, $html, false));
        } catch (\Throwable $exception) {
            Log::warning('Newsletter delivery failed', [
                'campaign_id' => $campaign->id,
                'recipient_id' => $recipient->id,
                'error' => $exception->getMessage(),
            ]);
            $this->markRecipient($recipient, NewsletterCampaignRecipient::STATUS_FAILED, 'DELIVERY_FAILED');

            return;
        }

        $this->markRecipient($recipient, NewsletterCampaignRecipient::STATUS_SENT, null);
    }

    public function sendTest(NewsletterCampaign $campaign, string $email, User $actor): void
    {
        $this->assertHasContent($campaign);
        $email = strtolower(trim($email));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'email' => ['Enter a valid email address'],
            ]);
        }

        $html = $this->renderer->html(
            $campaign,
            $this->renderer->dealsFor($campaign->offeringIdList()),
            null,
            true
        );

        Mail::to($email)->send(new NewsletterCampaignMail($campaign, $html, true));

        Log::info('Newsletter test email sent', [
            'campaign_id' => $campaign->id,
            'actor_id' => $actor->id,
        ]);
    }

    public function cancel(NewsletterCampaign $campaign, User $actor): NewsletterCampaign
    {
        if (! $campaign->isCancellable()) {
            throw new HttpException(409, 'This campaign cannot be cancelled.');
        }

        NewsletterCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', NewsletterCampaignRecipient::STATUS_QUEUED)
            ->update([
                'status' => NewsletterCampaignRecipient::STATUS_CANCELLED,
                'updated_at' => now(),
            ]);

        $campaign->status = NewsletterCampaign::STATUS_CANCELLED;
        $campaign->save();
        $this->refreshCounts($campaign);

        Log::info('Newsletter campaign cancelled', [
            'campaign_id' => $campaign->id,
            'actor_id' => $actor->id,
        ]);

        return $campaign->refresh();
    }

    public function unsubscribeByToken(string $token): NewsletterSubscriber
    {
        $subscriber = NewsletterSubscriber::query()
            ->where('unsubscribe_token', $token)
            ->first();

        if (! $subscriber instanceof NewsletterSubscriber) {
            throw new HttpException(404, 'That unsubscribe link is not valid.');
        }

        if ($subscriber->status !== NewsletterSubscriber::STATUS_UNSUBSCRIBED) {
            $subscriber->status = NewsletterSubscriber::STATUS_UNSUBSCRIBED;
            $subscriber->unsubscribed_at = now();
            $subscriber->save();
            Log::info('Newsletter subscriber unsubscribed', [
                'subscriber_id' => $subscriber->id,
            ]);
        }

        return $subscriber;
    }

    public function unsubscribe(NewsletterSubscriber $subscriber, User $actor): NewsletterSubscriber
    {
        if ($subscriber->status !== NewsletterSubscriber::STATUS_UNSUBSCRIBED) {
            $subscriber->status = NewsletterSubscriber::STATUS_UNSUBSCRIBED;
            $subscriber->unsubscribed_at = now();
            $subscriber->save();
            Log::info('Newsletter subscriber unsubscribed by admin', [
                'subscriber_id' => $subscriber->id,
                'actor_id' => $actor->id,
            ]);
        }

        return $subscriber->refresh();
    }

    public function resubscribe(NewsletterSubscriber $subscriber, User $actor): NewsletterSubscriber
    {
        $subscriber->status = NewsletterSubscriber::STATUS_SUBSCRIBED;
        $subscriber->subscribed_at = $subscriber->subscribed_at ?? now();
        $subscriber->unsubscribed_at = null;
        $subscriber->unsubscribe_token = NewsletterSubscriber::newUnsubscribeToken();
        $subscriber->save();

        Log::info('Newsletter subscriber resubscribed', [
            'subscriber_id' => $subscriber->id,
            'actor_id' => $actor->id,
        ]);

        return $subscriber->refresh();
    }

    public function patternUrl(): string
    {
        return $this->renderer->patternUrl();
    }

    public function preview(NewsletterCampaign $campaign): array
    {
        $html = $this->renderer->html(
            $campaign,
            $this->renderer->dealsFor($campaign->offeringIdList()),
            null,
            true
        );

        return [
            'subject' => $campaign->subject,
            'preview_text' => $campaign->preview_text,
            'language' => $campaign->language,
            'html' => $html,
            'active_subscribers' => $this->activeSubscriberCount(),
            'deals' => $this->renderer->dealsFor($campaign->offeringIdList()),
        ];
    }

    public function dispatchDueScheduled(): int
    {
        $due = NewsletterCampaign::query()
            ->where('status', NewsletterCampaign::STATUS_DRAFT)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->get();

        $dispatched = 0;
        foreach ($due as $campaign) {
            try {
                $this->assertSendable($campaign);
                if ($this->activeSubscriberCount() < 1) {
                    $campaign->status = NewsletterCampaign::STATUS_FAILED;
                    $campaign->save();
                    continue;
                }
                $campaign->status = NewsletterCampaign::STATUS_QUEUED;
                $campaign->recipient_count = $this->activeSubscriberCount();
                $campaign->queued_count = $campaign->recipient_count;
                $campaign->save();
                DispatchNewsletterCampaignJob::dispatch($campaign->id);
                $dispatched++;
            } catch (\Throwable $exception) {
                Log::warning('Scheduled newsletter dispatch skipped', [
                    'campaign_id' => $campaign->id,
                ]);
            }
        }

        return $dispatched;
    }

    private function assertSendable(NewsletterCampaign $campaign): void
    {
        if (! $campaign->isDraft()) {
            throw new HttpException(409, 'Only draft campaigns can be sent.');
        }
        $this->assertHasContent($campaign);
    }

    private function assertHasContent(NewsletterCampaign $campaign): void
    {
        $heading = trim((string) $campaign->heading);
        $body = trim((string) $campaign->body);
        $cta = NewsletterContentSanitizer::httpUrl($campaign->cta_url);
        if ($heading === '' && $body === '' && $campaign->offeringIdList() === [] && $cta === null) {
            throw new HttpException(422, 'Campaign content is empty.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private function normalized(array $payload, array $defaults = []): array
    {
        $data = $defaults;
        $isCreate = array_key_exists('status', $defaults);
        if (array_key_exists('name', $payload)) {
            $data['name'] = trim((string) $payload['name']);
        }
        if (array_key_exists('subject', $payload)) {
            $data['subject'] = trim((string) $payload['subject']);
        }
        if (array_key_exists('preview_text', $payload)) {
            $text = trim((string) $payload['preview_text']);
            $data['preview_text'] = $text === '' ? null : $text;
        }
        if (array_key_exists('language', $payload) || ($isCreate && ! isset($data['language']))) {
            $data['language'] = ($payload['language'] ?? NewsletterCampaign::LANGUAGE_EN) === NewsletterCampaign::LANGUAGE_FR
                ? NewsletterCampaign::LANGUAGE_FR
                : NewsletterCampaign::LANGUAGE_EN;
        }
        if (array_key_exists('heading', $payload)) {
            $heading = trim((string) $payload['heading']);
            $data['heading'] = $heading === '' ? null : $heading;
        }
        if (array_key_exists('body', $payload)) {
            $data['body'] = (string) $payload['body'];
        }
        if (array_key_exists('cta_label', $payload)) {
            $label = trim((string) $payload['cta_label']);
            $data['cta_label'] = $label === '' ? null : $label;
        }
        if (array_key_exists('cta_url', $payload)) {
            $data['cta_url'] = NewsletterContentSanitizer::httpUrl($payload['cta_url']);
        }
        if (array_key_exists('offering_ids', $payload) || $isCreate) {
            $ids = [];
            foreach ((array) ($payload['offering_ids'] ?? []) as $id) {
                $value = (int) $id;
                if ($value > 0) {
                    $ids[$value] = true;
                }
            }
            $offeringIds = array_keys($ids);
            if ($offeringIds !== []) {
                $offeringIds = CustomerOffering::query()
                    ->whereIn('id', $offeringIds)
                    ->whereIn('kind', [CustomerOfferingKinds::GOOD_DEAL, CustomerOfferingKinds::PROMOTION])
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }
            $data['offering_ids'] = $offeringIds;
        }
        if (array_key_exists('scheduled_at', $payload)) {
            $data['scheduled_at'] = $payload['scheduled_at'] ?: null;
        }

        return $data;
    }

    private function markRecipient(
        NewsletterCampaignRecipient $recipient,
        string $status,
        ?string $failureCode
    ): void {
        DB::transaction(function () use ($recipient, $status, $failureCode) {
            $locked = NewsletterCampaignRecipient::query()
                ->whereKey($recipient->id)
                ->lockForUpdate()
                ->first();
            if (! $locked instanceof NewsletterCampaignRecipient) {
                return;
            }
            if ($locked->status !== NewsletterCampaignRecipient::STATUS_QUEUED) {
                return;
            }
            $locked->status = $status;
            $locked->failure_code = $failureCode;
            $locked->sent_at = $status === NewsletterCampaignRecipient::STATUS_SENT ? now() : null;
            $locked->save();
            $this->refreshCounts($locked->campaign);
        });
    }

    private function refreshCounts(?NewsletterCampaign $campaign): void
    {
        if (! $campaign instanceof NewsletterCampaign) {
            return;
        }

        $campaign->refresh();
        $sent = NewsletterCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', NewsletterCampaignRecipient::STATUS_SENT)
            ->count();
        $failed = NewsletterCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', NewsletterCampaignRecipient::STATUS_FAILED)
            ->count();
        $queued = NewsletterCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', NewsletterCampaignRecipient::STATUS_QUEUED)
            ->count();

        $campaign->sent_count = $sent;
        $campaign->failed_count = $failed;
        $campaign->queued_count = $queued;
        $campaign->recipient_count = NewsletterCampaignRecipient::query()
            ->where('campaign_id', $campaign->id)
            ->count();

        if ($campaign->status === NewsletterCampaign::STATUS_CANCELLED) {
            $campaign->save();

            return;
        }

        if ($queued > 0) {
            $campaign->status = NewsletterCampaign::STATUS_SENDING;
        } elseif ($sent > 0 && $failed > 0) {
            $campaign->status = NewsletterCampaign::STATUS_PARTIALLY_SENT;
            $campaign->sent_at = $campaign->sent_at ?? now();
        } elseif ($sent > 0) {
            $campaign->status = NewsletterCampaign::STATUS_SENT;
            $campaign->sent_at = $campaign->sent_at ?? now();
        } elseif ($failed > 0) {
            $campaign->status = NewsletterCampaign::STATUS_FAILED;
        }

        $campaign->save();
    }
}
