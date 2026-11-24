<?php

namespace App\Modules\Workforce\Time\Policies;

use App\Core\Audit\AuditLogger;
use App\Core\Live\StaleVersionException;
use App\Core\Models\User;
use App\Core\Workforce\DayDeclaration;
use App\Core\Workforce\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-870 — mode B « confirm my day ». Only for employees whose EFFECTIVE policy on that day is B; never in the
 * future; within the policy's correction delay; half days only if allowed. Validation per policy (auto → approved
 * at once, otherwise a manager / HR decides through the requests inbox). A decided day is not rewritten by the
 * employee: a change after decision goes back to « declared » with the previous decision kept in the audit log.
 */
final class DayDeclarationService
{
    public function declare(Employee $employee, string $date, string $kind, ?string $note): DayDeclaration
    {
        $day = CarbonImmutable::parse($date)->startOfDay();
        if ($day->gt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['date' => __('time_policy.no_future_day')]);
        }
        $p = TimePolicyResolver::at($employee, $day);
        if ($p['mode'] !== 'B') {
            throw new \DomainException(__('time_policy.not_mode_b'));
        }
        if (! in_array($kind, DayDeclaration::KINDS, true) || (! $p['half_day_allowed'] && str_starts_with($kind, 'half_'))) {
            throw ValidationException::withMessages(['kind' => __('time_policy.bad_kind')]);
        }
        $delay = $p['correction_delay_days'] ?? 7;
        if ($day->lt(CarbonImmutable::today()->subDays($delay))) {
            throw ValidationException::withMessages(['date' => __('time_policy.too_late', ['days' => $delay])]);
        }

        return DB::transaction(function () use ($employee, $day, $kind, $note, $p) {
            $d = DayDeclaration::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
                ->whereDate('date', $day->toDateString())->lockForUpdate()->first();
            $before = $d?->only(['kind', 'status']);
            $values = ['kind' => $kind, 'note' => $note, 'policy_id' => $p['policy_id'],
                'status' => $p['validation'] === 'auto' ? 'approved' : 'declared', 'decided_by' => null, 'decided_at' => $p['validation'] === 'auto' ? now() : null, 'decision_reason' => null];
            if ($d) {
                $d->forceFill($values)->save();
            } else {
                $d = DayDeclaration::withoutGlobalScopes()->create($values + ['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'date' => $day->toDateString(), 'lock_version' => 0]);
            }
            $this->audit($d, 'declared', $before);

            return $d;
        });
    }

    public function decide(DayDeclaration $d, User $manager, bool $approve, int $expectedVersion, ?string $reason): DayDeclaration
    {
        return DB::transaction(function () use ($d, $manager, $approve, $expectedVersion, $reason) {
            $d = DayDeclaration::withoutGlobalScopes()->where('company_id', $d->company_id)->where('id', $d->id)->lockForUpdate()->firstOrFail();
            if ((int) $d->lock_version !== $expectedVersion) {
                throw new StaleVersionException($d, $expectedVersion);
            }
            if ($d->status !== 'declared') {
                throw new \DomainException(__('time_policy.already_decided'));
            }
            $d->forceFill(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $manager->id, 'decided_at' => now(), 'decision_reason' => $reason])->save();
            \App\Modules\Workforce\Requests\RequestDecisionNotifier::afterCommit((int) $d->company_id, (int) $d->employee_id, 'day', (bool) $approve, $reason, ['date' => \App\Modules\Workforce\Requests\RequestDecisionNotifier::day($d->date)], 'day_declaration:'.$d->id); // ADR-895
            $this->audit($d, $approve ? 'approved' : 'rejected', null);

            return $d;
        });
    }

    private function audit(DayDeclaration $d, string $action, ?array $before): void
    {
        try {
            app(AuditLogger::class)->logCompany($d->company_id, 'workforce.day_declaration.'.$action, 'day_declaration', (string) $d->id,
                ['diffBefore' => $before, 'diffAfter' => ['date' => $d->date?->toDateString(), 'kind' => $d->kind, 'status' => $d->status]]);
        } catch (\Throwable) {
        }
    }
}
