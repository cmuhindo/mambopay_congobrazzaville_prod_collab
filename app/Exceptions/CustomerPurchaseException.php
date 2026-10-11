<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Customer purchase rejection that is not a field ValidationException.
 *
 * Used for PAYMENT_PROVIDER_UNSUPPORTED so the envelope code is not
 * overwritten as VALIDATION_ERROR.
 */
class CustomerPurchaseException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $httpStatus = 422,
        public readonly mixed $errors = null,
    ) {
        parent::__construct($message);
    }
}
