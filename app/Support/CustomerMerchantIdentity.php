<?php

namespace App\Support;

use App\Models\Merchant;

/**
 * Customer-safe merchant identity. One logo URL, no admin ranking or paths.
 */
final class CustomerMerchantIdentity
{
    /**
     * @return array{id: int, merchant_name: string, scope: string, logo_url: string|null}|null
     */
    public static function payload(?Merchant $merchant): ?array
    {
        if ($merchant === null) {
            return null;
        }

        return [
            'id' => $merchant->id,
            'merchant_name' => $merchant->merchant_name,
            'scope' => 'merchant',
            'logo_url' => $merchant->logoUrl(),
        ];
    }
}
