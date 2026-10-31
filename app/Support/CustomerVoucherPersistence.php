<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

final class CustomerVoucherPersistence
{
    /**
     * Include customer_id only on schemas that support it.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public static function withOptionalCustomerId(
        array $attributes,
        int $customerId
    ): array {
        if (Schema::hasColumn('customer_vouchers', 'customer_id')) {
            $attributes['customer_id'] = $customerId;
        }

        return $attributes;
    }
}
