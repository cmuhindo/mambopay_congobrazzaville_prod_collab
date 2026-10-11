<?php

namespace App\Support;

use App\Models\Customer;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Private customer inbox channel. Only the authenticated Customer may
 * subscribe to `customer.{theirId}`.
 */
final class CustomerNotificationChannelAuthorizer
{
    public static function canSubscribe(?Authenticatable $user, int $customerId): bool
    {
        return $user instanceof Customer && (int) $user->id === $customerId && $customerId > 0;
    }
}
