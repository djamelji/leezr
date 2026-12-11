<?php

namespace App\Core\Billing\Exceptions;

use RuntimeException;

/**
 * ADR-962.97 — the provider (or the local guard before it) DEFINITELY did not refund : nothing left, the operation is
 * failed and its amount released. Any other exception during a refund call is an UNKNOWN outcome (kept requested).
 */
class RefundRejected extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $code_ = null)
    {
        parent::__construct($message);
    }
}
