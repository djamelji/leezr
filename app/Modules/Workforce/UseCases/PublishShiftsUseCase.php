<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PublishShiftsUseCase
{
    /**
     * Publish a batch of draft shifts atomically.
     * All shifts must pass validation or none are published (I8).
     *
     * C2.2.1 — $acknowledgeUnverifiable : the publisher explicitly accepts that critical checks could not be verified (with
     * a reason) ; $expectedEligible : SELECTIVE publication — only the eligible shifts of the selection are published, and
     * the server recomputes that list : if it differs from what the publisher saw, nothing is published.
     *
     * @param  array<int>  $shiftIds
     * @param  array<int>|null  $expectedEligible
     * @return Collection<Shift>
     */
    public function execute(int $companyId, array $shiftIds, ?string $complianceReason = null, ?int $actorId = null, bool $acknowledgeUnverifiable = false, ?array $expectedEligible = null): Collection
    {
        return DB::transaction(function () use ($companyId, $shiftIds, $complianceReason, $actorId, $acknowledgeUnverifiable, $expectedEligible) {
            $keptDraft = [];
            if ($expectedEligible !== null) {
                Shift::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $shiftIds)->lockForUpdate()->get(['id']);
                $plan = app(\App\Modules\Workforce\Planning\Compliance\PublicationPlanner::class)->plan($companyId, $shiftIds);
                $expected = array_values(array_unique(array_map('intval', $expectedEligible)));
                sort($expected);
                if ($plan['publish'] === []) {
                    throw new \App\Modules\Workforce\Exceptions\PlanningComplianceRefused($plan['report'] ?? [], 'planning_compliance_nothing_eligible', $this->planPayload($plan));
                }
                if ($plan['publish'] !== $expected) {
                    throw new \App\Modules\Workforce\Exceptions\PlanningComplianceRefused($plan['report'] ?? [], 'planning_compliance_plan_changed', $this->planPayload($plan));
                }
                $shiftIds = $plan['publish'];
                $keptDraft = $plan['keep_draft'];
            }
            // Lock shifts for update (CORR #6)
            $shifts = Shift::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereIn('id', $shiftIds)
                ->lockForUpdate()
                ->get();

            if ($shifts->count() !== count($shiftIds)) {
                throw new \DomainException(__('workforce_errors.some_shifts_were_not_found_or_do'));
            }

            $now = now();

            // Validate each shift
            foreach ($shifts as $shift) {
                // I7: Must be draft
                if ($shift->status !== Shift::STATUS_DRAFT) {
                    throw new \DomainException(__('workforce_errors.shift_is_not_in_draft_status_current', ['p1' => $shift->id, 'p2' => $shift->status]));
                }

                // I3: Employee active
                $employee = Employee::withoutGlobalScopes()
                    ->where('id', $shift->employee_id)
                    ->where('company_id', $companyId)
                    ->first();

                if (! $employee || $employee->status !== Employee::STATUS_ACTIVE) {
                    throw new \DomainException(__('workforce_errors.shift_employee_is_not_active', ['p1' => $shift->id]));
                }

                // I4: Contract active
                $contract = $employee->currentContract;
                if (! $contract || $contract->status !== EmploymentContract::STATUS_ACTIVE) {
                    throw new \DomainException(__('workforce_errors.shift_employee_has_no_active_contract', ['p1' => $shift->id]));
                }

                // I1: No leave overlap
                $dateString = $shift->date->toDateString();
                $hasLeave = LeaveRequest::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('employee_id', $shift->employee_id)
                    ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
                    ->where('date_from', '<=', $dateString)
                    ->where('date_to', '>=', $dateString)
                    ->exists();

                if ($hasLeave) {
                    throw new \DomainException(__('workforce_errors.shift_employee_has_approved_leave_on', ['p1' => $shift->id, 'p2' => $dateString]));
                }

                // I2: No double booking (check against non-batch shifts + within batch)
                $hasOverlap = Shift::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('employee_id', $shift->employee_id)
                    ->where('id', '!=', $shift->id)
                    ->whereNotIn('id', $shiftIds)
                    ->overlapping($shift->start_at, $shift->end_at)
                    ->exists();

                if ($hasOverlap) {
                    throw new \DomainException(__('workforce_errors.shift_employee_already_has_a_shift_during', ['p1' => $shift->id]));
                }

                // LOT F → C2.2 : the effective work-time rules are re-checked below for the whole batch by the prospective
                // compliance engine (same resolver, plus weekly rest, worked days, series, rolling limits), not shift by shift.
            }

            // Check for intra-batch overlaps (same employee, overlapping times within the batch)
            $byEmployee = $shifts->groupBy('employee_id');
            foreach ($byEmployee as $employeeId => $employeeShifts) {
                $sorted = $employeeShifts->sortBy('start_at')->values();
                for ($i = 0; $i < $sorted->count() - 1; $i++) {
                    for ($j = $i + 1; $j < $sorted->count(); $j++) {
                        if ($sorted[$i]->start_at < $sorted[$j]->end_at && $sorted[$i]->end_at > $sorted[$j]->start_at) {
                            throw new \DomainException(__('workforce_errors.shifts_and_overlap_for_the_same_employee', ['p1' => $sorted[$i]->id, 'p2' => $sorted[$j]->id]));
                        }
                    }
                }
            }

            // C2.2 (ADR-907) — prospective compliance of what will be published, re-evaluated by the server whatever the
            // client (screen, API, replacement, swap) : a breach of an imperative rule blocks (no confirmation lifts it) ;
            // a company constraint asking for approval needs a written reason ; the rest is reported, never « compliant »
            // when a rule is missing or to review.
            $reason = trim((string) $complianceReason);
            $report = app(\App\Modules\Workforce\Planning\Compliance\PlanningComplianceEngine::class)->evaluate(
                $companyId, $shifts->pluck('employee_id')->unique()->values()->all(),
                $shifts->min(fn ($s) => $s->date->toDateString()), $shifts->max(fn ($s) => $s->date->toDateString()),
                ['batch' => $shiftIds, 'resulting' => true], // C2.2.1 : the planning as it will be published (other drafts stay out)
            );
            if ($report['blocking']) {
                throw new \App\Modules\Workforce\Exceptions\PlanningComplianceRefused($report, 'planning_compliance_blocked');
            }
            if ($report['needs_approval'] && mb_strlen($reason) < 5) {
                throw new \App\Modules\Workforce\Exceptions\PlanningComplianceRefused($report, 'planning_compliance_reason_required');
            }
            if ($report['referential_incomplete'] ?? false) { // C2.2.1 — no checkbox lifts a missing Market referential
                throw new \App\Modules\Workforce\Exceptions\PlanningComplianceRefused($report, 'planning_compliance_referential_incomplete');
            }
            if ($report['needs_acknowledgement'] && (! $acknowledgeUnverifiable || mb_strlen($reason) < 5)) {
                throw new \App\Modules\Workforce\Exceptions\PlanningComplianceRefused($report, 'planning_compliance_ack_required');
            }
            $compliance = [
                'status' => $report['status'],
                'reason' => $report['needs_approval'] || $report['needs_acknowledgement'] ? mb_substr($reason, 0, 500) : null,
                // C2.2.1 — published knowingly NOT verified on these points (never a derogation, never « compliant »)
                'unverified_acknowledged' => $report['needs_acknowledgement'] ? collect($report['critical_unverifiable'])->map(fn ($u) => ['employee_id' => $u['employee_id'], 'key' => $u['key'], 'cause' => $u['cause']])->values()->all() : null,
                'acknowledged_by' => $report['needs_acknowledgement'] ? $actorId : null,
                'kept_draft' => $keptDraft ? array_column($keptDraft, 'shift_id') : null,
                'checked_at' => $now->toIso8601String(),
            ];

            // All validated — publish all
            foreach ($shifts as $shift) {
                $shift->transitionTo(Shift::STATUS_PUBLISHED);
                $shift->published_at = $now;
                $shift->metadata = array_merge($shift->metadata ?? [], ['compliance' => array_filter($compliance, fn ($v) => $v !== null)]);
                $shift->save();
            }

            app(AuditLogger::class)->logCompany(
                companyId: $companyId,
                action: 'shifts.published',
                targetType: 'shift',
                // ADR-910 (GA-38) — the ids list overflowed target_id (100 chars : > ~20 shifts = SQL error, the whole
                // publication rolled back) ; the batch is identified by its first shift and size, every id stays in metadata
                targetId: count($shiftIds) === 1 ? (string) $shiftIds[0] : 'batch:'.min($shiftIds).'+'.(count($shiftIds) - 1),
                options: [
                    'metadata' => [
                        'category' => 'workforce.planning',
                        'shift_count' => count($shiftIds),
                        'shift_ids' => $shiftIds,
                        'affected_employee_ids' => $shifts->pluck('employee_id')->unique()->values()->all(),
                        // C2.2 — what the engine said at publication, and the reason given for a company exception
                        'compliance' => $compliance + ['findings' => collect($report['employees'])->flatMap(fn ($e) => collect($e['findings'])->where('in_batch', true)
                            ->map(fn ($f) => ['employee_id' => $e['employee_id'], 'check' => $f['check'], 'severity' => $f['severity'], 'dates' => $f['dates']]))->values()->all()],
                        'actor_id' => $actorId,
                    ],
                ],
            );

            // ADR-717 — intention de notification enregistrée DANS la transaction (durable, atomique avec
            // la publication). Le flush post-commit (+ commande planifiée) l'enverra via PlanningNotifier.
            app(\App\Modules\Workforce\Services\PlanningOutbox::class)->enqueuePublished($companyId, $shifts);

            return $shifts;
        });
    }

    private function planPayload(array $plan): array
    {
        return ['publish' => $plan['publish'], 'keep_draft' => $plan['keep_draft']];
    }
}
