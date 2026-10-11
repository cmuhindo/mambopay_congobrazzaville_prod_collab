<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\CustomerNotification;
use Illuminate\Database\Eloquent\Builder;

/**
 * Customer inbox ownership. The authenticated Customer row is the only owner.
 * Query parameters such as customer_id= or msisdn= must never be used here.
 */
final class CustomerNotificationAuthorizer
{
    /**
     * @param  Builder<CustomerNotification>  $query
     * @return Builder<CustomerNotification>
     */
    public static function constrainToOwner(Builder $query, Customer $customer): Builder
    {
        return $query->where('customer_id', (int) $customer->id);
    }

    public static function owns(Customer $customer, CustomerNotification $notification): bool
    {
        return (int) $notification->customer_id === (int) $customer->id;
    }
}
