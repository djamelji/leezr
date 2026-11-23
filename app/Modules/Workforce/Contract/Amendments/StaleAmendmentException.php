<?php

namespace App\Modules\Workforce\Contract\Amendments;

use App\Core\Workforce\EmploymentContractAmendment;

/** ADR-867 — the amendment (or the situation it relies on) changed since it was read: 409 with the current state. */
class StaleAmendmentException extends \RuntimeException
{
    public function __construct(public readonly EmploymentContractAmendment $current, ?string $message = null)
    {
        parent::__construct($message ?? __('amendments.stale'));
    }
}
