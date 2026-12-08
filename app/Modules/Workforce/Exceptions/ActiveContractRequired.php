<?php

namespace App\Modules\Workforce\Exceptions;

/**
 * ADR-950.1 (B) — shift rule I4 refused : the planning answers with a code so the screen can offer the fix
 * (enter / activate the contract) instead of a dead end. Still a DomainException : every existing catch keeps working.
 */
class ActiveContractRequired extends \DomainException
{
    public function __construct(public readonly int $employeeId)
    {
        parent::__construct(__('workforce_errors.employee_must_have_an_active_contract'));
    }

    public function toPayload(): array
    {
        return ['message' => $this->getMessage(), 'code' => 'active_contract_required', 'employee_id' => $this->employeeId];
    }
}
