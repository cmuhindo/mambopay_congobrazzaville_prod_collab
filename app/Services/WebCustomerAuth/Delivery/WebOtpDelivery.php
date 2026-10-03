<?php

namespace App\Services\WebCustomerAuth\Delivery;

/**
 * Delivery channel for Stage 34 Web OTP codes.
 *
 * Deliberately separate from the legacy SMS service. An implementation must
 * throw WebOtpDeliveryUnavailable rather than report success when it cannot
 * deliver, and must never log the code.
 */
interface WebOtpDelivery
{
    public function isAvailable(): bool;

    /**
     * @throws WebOtpDeliveryUnavailable
     */
    public function send(string $msisdn, string $code, string $purpose): void;
}
