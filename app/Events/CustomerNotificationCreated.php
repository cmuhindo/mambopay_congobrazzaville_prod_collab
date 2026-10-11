<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Fired after a customer inbox row is created.
 *
 * When broadcasting is configured, this is delivered on the private
 * `customer.{id}` channel. Flutter's primary path is the owner-scoped
 * sync endpoint; this event must never go on a public channel.
 */
class CustomerNotificationCreated implements ShouldBroadcastNow
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly int $customerId,
        public readonly int $notificationId,
    ) {
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('customer.'.$this->customerId)];
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    /**
     * @return array<string, int>
     */
    public function broadcastWith(): array
    {
        return [
            'customer_id' => $this->customerId,
            'notification_id' => $this->notificationId,
        ];
    }
}
