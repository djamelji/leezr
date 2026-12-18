<?php

namespace App\Modules\Workforce\Payroll;

use App\Core\Audit\AuditLogger;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;
use App\Modules\Workforce\UseCases\LockTimesheetUseCase;
use Illuminate\Support\Facades\DB;

/**
 * ADR-910 R0 — completing a payroll period without 220 manual operations, and never by a note :
 *  - a NAMED exclusion (person, reason from a closed list, written note, author, date — audited), only for a person
 *    without a prepared line, only while the period is neither validated nor exported ;
 *  - generation of the draft timesheets of the days nobody covers (one sheet per uncovered range of the period) —
 *    approval stays the manager's decision ;
 *  - locking, for payroll, of the APPROVED sheets that cover the period (one action instead of one per person).
 */
final class PayrollPreparationService
{
    public const HOURS_DECISIONS = ['transmit_for_valuation', 'carry_over'];

    /**
     * R1.1 — propose an exclusion : only a reason the server can check (PayrollExclusionPolicy), only for a person not
     * prepared ; a verified reason must hold NOW, a declared one needs a reference and waits for another person's
     * approval. Every decision goes to the run's history and the audit log.
     */
    public function exclude(PayrollRun $run, User $actor, int $employeeId, string $reason, string $note, ?string $reference = null): PayrollRun
    {
        $this->assertOpen($run);
        if (! in_array($reason, PayrollExclusionPolicy::reasons(), true) || mb_strlen(trim($note)) < 5) {
            throw new \DomainException(__('payroll_population.exclusion_unknown'));
        }
        $person = collect(PayrollPopulation::summary($run)['people'])->firstWhere('employee_id', $employeeId);
        if (! $person) {
            throw new \DomainException(__('payroll_population.exclusion_unknown'));
        }
        if (in_array($person['state'], ['calculated', 'blocked'], true)) {
            throw new \DomainException(__('payroll_population.exclusion_only_missing'));
        }
        $x = ['reason' => $reason, 'note' => trim($note), 'reference' => $reference !== null ? trim($reference) : null, 'by' => $actor->id, 'at' => now()->toIso8601String()];
        $ev = PayrollExclusionPolicy::evaluate($run, Employee::withoutGlobalScopes()->where('company_id', $run->company_id)->findOrFail($employeeId), $x);
        if ($ev['status'] === 'invalid') {
            throw new \DomainException($ev['problem']);
        }
        $meta = $run->metadata ?? [];
        $meta['exclusions'][$employeeId] = $x;
        $meta['exclusion_history'][] = ['employee_id' => $employeeId, 'event' => 'proposed', 'reason' => $reason, 'reference' => $x['reference'], 'evidence' => $ev['evidence'], 'by' => $actor->id, 'at' => $x['at']];
        $run->metadata = $meta;
        $run->save();
        $this->audit($run, $actor, 'payroll_run.employee_excluded', ['employee_id' => $employeeId, 'reason' => $reason, 'note' => trim($note), 'reference' => $x['reference'], 'status' => $ev['status'], 'evidence' => $ev['evidence']]);

        return $run;
    }

    /** Four eyes : a declared exclusion is approved by ANOTHER person entitled to validate payroll — never its author. */
    public function approveExclusion(PayrollRun $run, User $actor, int $employeeId): PayrollRun
    {
        $this->assertOpen($run);
        $meta = $run->metadata ?? [];
        $x = $meta['exclusions'][$employeeId] ?? null;
        if (! $x || ! in_array($x['reason'] ?? null, PayrollExclusionPolicy::DECLARED, true) || ! empty($x['approved_by'])) {
            throw new \DomainException(__('payroll_population.exclusion.nothing_to_approve'));
        }
        if ((int) $x['by'] === (int) $actor->id) {
            throw new \DomainException(__('payroll_population.exclusion.self_approval'));
        }
        $meta['exclusions'][$employeeId] += ['approved_by' => $actor->id, 'approved_at' => now()->toIso8601String()];
        $meta['exclusion_history'][] = ['employee_id' => $employeeId, 'event' => 'approved', 'by' => $actor->id, 'at' => now()->toIso8601String()];
        $run->metadata = $meta;
        $run->save();
        $this->audit($run, $actor, 'payroll_run.employee_exclusion_approved', ['employee_id' => $employeeId, 'proposed_by' => $x['by']]);

        return $run;
    }

    public function unexclude(PayrollRun $run, User $actor, int $employeeId): PayrollRun
    {
        $this->assertOpen($run);
        $meta = $run->metadata ?? [];
        unset($meta['exclusions'][$employeeId]);
        $meta['exclusion_history'][] = ['employee_id' => $employeeId, 'event' => 'removed', 'by' => $actor->id, 'at' => now()->toIso8601String()];
        $run->metadata = $meta;
        $run->save();
        $this->audit($run, $actor, 'payroll_run.employee_exclusion_removed', ['employee_id' => $employeeId]);

        return $run;
    }

    /**
     * R1.1 — hours no validated rule values (beyond the inherited threshold, or a counting tranche without validated
     * rate) are NEVER turned into unpaid hours : the line stays blocked until an explicit decision on their exact
     * quantity — transmitted to the payroll manager as a quantity to value, or carried to the next period as an
     * adjustment still to qualify. The amount of the line is then shown and exported as INCOMPLETE.
     */
    public function decideHours(PayrollRun $run, User $actor, int $employeeId, string $decision, string $note, ?int $expectedMinutes = null): PayrollRun
    {
        return DB::transaction(function () use ($run, $actor, $employeeId, $decision, $note, $expectedMinutes) {
            $current = PayrollRun::withoutGlobalScopes()->where('company_id', $run->company_id)->lockForUpdate()->findOrFail($run->id);

            return $this->recordHours($current, $actor, $employeeId, $decision, $note, $expectedMinutes);
        });
    }

    private function recordHours(PayrollRun $run, User $actor, int $employeeId, string $decision, string $note, ?int $expectedMinutes): PayrollRun
    {
        $this->assertOpen($run);
        if (PayrollStaleness::of($run)['stale']) {
            throw new \DomainException(__('payroll_population.recompute_required'));
        }
        if (! in_array($decision, self::HOURS_DECISIONS, true) || mb_strlen(trim($note)) < 5) {
            throw new \DomainException(__('payroll_population.hours.invalid'));
        }
        $line = $run->lines()->where('company_id', $run->company_id)->where('employee_id', $employeeId)->lockForUpdate()->first(['id', 'anomalies']);
        $minutes = $line ? PayrollPopulation::hoursToDecide((array) $line->anomalies) : 0;
        if ($minutes <= 0) {
            throw new \DomainException(__('payroll_population.hours.nothing'));
        }
        if ($expectedMinutes !== null && $expectedMinutes !== $minutes) {
            throw new \DomainException(__('payroll_population.hours.changed'));
        }
        $meta = $run->metadata ?? [];
        $meta['hours_decisions'][$employeeId] = ['decision' => $decision, 'minutes' => $minutes, 'note' => trim($note), 'by' => $actor->id, 'at' => now()->toIso8601String()];
        $run->metadata = $meta;
        $run->save();
        $this->audit($run, $actor, 'payroll_run.hours_decided', ['employee_id' => $employeeId, 'decision' => $decision, 'minutes' => $minutes, 'note' => trim($note)]);

        return $run;
    }

    /** Draft timesheets for the uncovered days of the missing people ; returns the number generated. */
    public function generateMissing(PayrollRun $run, User $actor, ?array $scope = null): int
    {
        $this->assertOpen($run);
        $n = 0;
        foreach ($this->timePopulation($run, $scope) as $e) {
            $src = PayrollTimeSource::for($e, $run->period_start->toDateString(), $run->period_end->toDateString());
            foreach ($src['free'] as $r) {
                try {
                    app(GenerateTimesheetUseCase::class)->execute((int) $run->company_id, (int) $e->id, $r['from'], $r['to']);
                    $n++;
                } catch (\DomainException $x) {
                    // an overlapping sheet in another state exists : it is listed as « pending » in the population
                    logger()->info('[payroll.prepare] sheet not generated', ['employee_id' => $e->id, 'range' => $r, 'reason' => $x->getMessage()]);
                }
            }
        }
        $this->audit($run, $actor, 'payroll_run.timesheets_generated', ['count' => $n]);

        return $n;
    }

    private function timePopulation(PayrollRun $run, ?array $scope): \Illuminate\Support\Collection
    {
        $exclusions = PayrollPopulation::exclusions($run);
        $acts = \App\Core\System\SchemaGate::ready('acts');

        return PayrollPopulation::expected($run)->filter(fn ($e) =>
            ! isset($exclusions[$e->id]) && (! $acts || $e->isSalaried()) && ($scope === null || in_array($e->id, $scope, true)));
    }

    /** Lock the approved sheets of the in-scope population, never a withdrawn payroll participant. */
    public function lockApproved(PayrollRun $run, User $actor, ?array $scope = null): int
    {
        $this->assertOpen($run);
        $ids = $this->timePopulation($run, $scope)->pluck('id');
        $n = 0;
        TimesheetPeriod::withoutGlobalScopes()->where('company_id', $run->company_id)->whereIn('employee_id', $ids)
            ->where('status', TimesheetPeriod::STATUS_APPROVED)
            ->whereDate('period_start', '<=', $run->period_end->toDateString())->whereDate('period_end', '>=', $run->period_start->toDateString())
            ->get()->each(function (TimesheetPeriod $p) use ($actor, &$n) {
                app(LockTimesheetUseCase::class)->execute($p, (int) $actor->id);
                $n++;
            });
        $this->audit($run, $actor, 'payroll_run.timesheets_locked', ['count' => $n]);

        return $n;
    }

    private function assertOpen(PayrollRun $run): void
    {
        if (! in_array($run->status, [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_COMPUTED], true)) {
            throw new \DomainException(__('payroll_population.exclusion_status'));
        }
    }

    private function audit(PayrollRun $run, User $actor, string $action, array $meta): void
    {
        app(AuditLogger::class)->logCompany(companyId: (int) $run->company_id, action: $action, targetType: 'payroll_run', targetId: (string) $run->id,
            options: ['actorId' => $actor->id, 'metadata' => ['category' => 'workforce.payroll'] + $meta]);
    }
}
