<?php

namespace App\Core\Billing\SpendIntents;

/** Billing Lot 6b — an immediate settlement that cannot start (reason code + HTTP status + data for the client). */
class SpendIntentRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 422, public readonly array $data = [])
    {
        parent::__construct($reason);
    }
}
