<?php

namespace App\Modules\Workforce\Documents;

/** ADR-962.76 — a supporting document refused by the antivirus policy (nothing kept). */
final class QuarantineRefused extends \DomainException
{
    public function __construct(public readonly string $reason, public readonly string $verdict, public readonly ?string $engine)
    {
        parent::__construct($reason);
    }
}
