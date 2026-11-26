<?php

namespace App\Modules\Workforce\Planning\Swaps;

/** A swap refused by its own rules or by a planning invariant ; $refusal names a refusal the screen can act on (C2.2.1). */
class SwapException extends \DomainException
{
    public function __construct(string $message = '', public ?string $refusal = null)
    {
        parent::__construct($message);
    }
}
