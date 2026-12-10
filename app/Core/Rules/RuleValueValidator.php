<?php

namespace App\Core\Rules;

/**
 * ADR-962.75 — a rule whose value is a structured list (e.g. a reference catalog) is validated ITEM by item before a
 * version is proposed or published : an invalid entry is refused with its reason, never normalised silently later.
 * The implementation lives in the module that owns the meaning of the items (Core stays free of business rules).
 */
interface RuleValueValidator
{
    /** @throws \InvalidArgumentException listing the invalid entries */
    public function validate(array $value): void;
}
