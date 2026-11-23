<?php

namespace App\Modules\Workforce\Contract\Amendments;

/** ADR-867 — a business rule refused the amendment operation (422, field-keyed). */
class AmendmentException extends \DomainException
{
    public function __construct(string $message, public readonly string $field = 'amendment')
    {
        parent::__construct($message);
    }
}
