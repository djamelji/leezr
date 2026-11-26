<?php

namespace App\Modules\Workforce\Exceptions;

/**
 * C2.2 (ADR-907) — a publication refused by the prospective compliance engine : a breach of an imperative rule
 * (`planning_compliance_blocked`, no confirmation lifts it) or a company constraint whose behaviour asks for a written
 * reason (`planning_compliance_reason_required`). Carries the full report so the screen says who, what, when, which
 * rule and what to do.
 */
class PlanningComplianceRefused extends \DomainException
{
    public function __construct(public array $report, public bool $reasonOnly)
    {
        parent::__construct(__($reasonOnly ? 'planning_compliance.publish_reason_required' : 'planning_compliance.publish_blocked'));
    }

    public function toPayload(): array
    {
        return [
            'message' => $this->getMessage(),
            'code' => $this->reasonOnly ? 'planning_compliance_reason_required' : 'planning_compliance_blocked',
            'compliance' => $this->report,
        ];
    }
}
