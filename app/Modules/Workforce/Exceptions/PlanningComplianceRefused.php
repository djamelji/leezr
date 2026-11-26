<?php

namespace App\Modules\Workforce\Exceptions;

/**
 * C2.2 (ADR-907) — a publication refused by the prospective compliance engine. Carries the full report so the screen says
 * who, what, when, which rule and what to do.
 *  - `planning_compliance_blocked` : a breach of an imperative rule — no confirmation lifts it ;
 *  - `planning_compliance_reason_required` : a company constraint whose behaviour asks for a written reason ;
 *  - `planning_compliance_referential_incomplete` (C2.2.1) : the Market's essential working-time referential is missing —
 *    no acknowledgement lifts it, only the Platform completes it ;
 *  - `planning_compliance_ack_required` (C2.2.1) : a critical check could not be verified — publishing needs an explicit,
 *    recorded acknowledgement with a reason (published « not verified », never « compliant », never a derogation) ;
 *  - `planning_compliance_plan_changed` (C2.2.1) : a selective publication whose eligible shifts differ from the preview ;
 *  - `planning_compliance_nothing_eligible` (C2.2.1) : no shift of the selection can be published.
 */
class PlanningComplianceRefused extends \DomainException
{
    private const MESSAGES = [
        'planning_compliance_blocked' => 'planning_compliance.publish_blocked',
        'planning_compliance_reason_required' => 'planning_compliance.publish_reason_required',
        'planning_compliance_ack_required' => 'planning_compliance.publish_ack_required',
        'planning_compliance_referential_incomplete' => 'planning_compliance.publish_referential_incomplete',
        'planning_compliance_plan_changed' => 'planning_compliance.publish_plan_changed',
        'planning_compliance_nothing_eligible' => 'planning_compliance.publish_nothing_eligible',
    ];

    public function __construct(public array $report, public string $refusal, public ?array $plan = null)
    {
        parent::__construct(__(self::MESSAGES[$refusal], ['market' => $report['market_key'] ?? '—',
            'rules' => implode(', ', array_map(fn ($u) => $u['message'], $report['referential_missing'] ?? []))]));
    }

    public function toPayload(): array
    {
        return ['message' => $this->getMessage(), 'code' => $this->refusal, 'compliance' => $this->report] + ($this->plan !== null ? ['plan' => $this->plan] : []);
    }
}
