<?php

namespace App\Services\WebCustomerAuth\Delivery;

/**
 * Default when no Web OTP provider is configured: fail closed.
 */
final class UnavailableWebOtpDelivery implements WebOtpDelivery
{
    public function isAvailable(): bool
    {
        return false;
    }

    public function send(string $msisdn, string $code, string $purpose): void
    {
        throw new WebOtpDeliveryUnavailable('No Web OTP delivery provider is configured.');
    }
}
