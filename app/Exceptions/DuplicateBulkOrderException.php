<?php

namespace App\Exceptions;

use App\Models\BulkOrder;
use RuntimeException;

/**
 * A new submission matches an existing logical bulk upload.
 *
 * The order already stored is the identity returned to the client.
 */
class DuplicateBulkOrderException extends RuntimeException
{
    public function __construct(public readonly BulkOrder $order)
    {
        parent::__construct('DUPLICATE_BULK_ORDER');
    }
}
