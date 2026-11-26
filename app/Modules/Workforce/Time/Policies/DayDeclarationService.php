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
 * C2.3 — mode B is a DECLARATION : of hours on a contract counted in hours (start, end, break → minutes ; hourly tracking
 * kept), of days and half days on a contract the Market counts in days (never converted into hours). The employee
 * declares, or a person allowed to correct time (`workforce.time_manage`, within the perimeter) declares for them
 * (`declared_by`). A week can be declared at once (each day is the same rule).
 *
 * ADR-870 — mode B « confirm my day ». Only for employees whose EFFECTIVE policy on that day is B; never in the
 * future; within the policy's correction delay; half days only if allowed. Validation per policy (auto → approved
 * at once, otherwise a manager / HR decides through the requests inbox). A decided day is not rewritten by the
 * employee: a change after decision goes back to « declared » with the previous decision kept in the audit log.
 */
final class DayDeclarationService
{
    public function declare(Employee $employee, string $date, string $kind, ?string $note, array $hours = [], ?int $declaredBy = null): DayDeclaration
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
        $c23 = \App\Core\System\SchemaGate::ready('tracking_modes');
        $timing = $c23 ? $this->timing($p['tracking'] ?? 'days', $kind, $hours) : [];
        $delay = $p['correction_delay_days'] ?? 7;
        if ($day->lt(CarbonImmutable::today()->subDays($delay))) {
            throw ValidationException::withMessages(['date' => __('time_policy.too_late', ['days' => $delay])]);
        }

        return DB::transaction(function () use ($employee, $day, $kind, $note, $p, $timing, $c23, $declaredBy) {
            $d = DayDeclaration::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
                ->whereDate('date', $day->toDateString())->lockForUpdate()->first();
            $before = $d?->only(['kind', 'status']);
            $values = ['kind' => $kind, 'note' => $note, 'policy_id' => $p['policy_id'],
                'status' => $p['validation'] === 'auto' ? 'approved' : 'declared', 'decided_by' => null, 'decided_at' => $p['validation'] === 'auto' ? now() : null, 'decision_reason' => null]
                + ($c23 ? $timing + ['counting' => $p['counting'] ?? 'days', 'declared_by' => $declaredBy] : []);
            if ($d) {
                $d->forceFill($values)->save();
            } else {
                $d = DayDeclaration::withoutGlobalScopes()->create($values + ['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'date' => $day->toDateString(), 'lock_version' => 0]);
            }
            $this->audit($d, 'declared', $declaredBy ? ($before ?? []) + ['declared_by' => $declaredBy] : $before);

            return $d;
        });
    }

    /**
     * C2.3 — the time of a declared day. Hours counting : a worked day needs start and end (an end before the start ends
     * the next day), the break is deducted, never more than 24 h ; half days do not exist in hours. Days counting : no
     * hours are kept (a day is never converted into hours).
     */
    private function timing(string $tracking, string $kind, array $h): array
    {
        $none = ['start_time' => null, 'end_time' => null, 'break_minutes' => null, 'worked_minutes' => null];
        if ($tracking !== 'hours') {
            return $none;
        }
        if (str_starts_with($kind, 'half_')) {
            throw ValidationException::withMessages(['kind' => __('time_policy.half_day_hours')]);
        }
        if ($kind !== 'worked') {
            return $none;
        }
        $re = '/^([01]\d|2[0-3]):[0-5]\d$/';
        $start = (string) ($h['start_time'] ?? '');
        $end = (string) ($h['end_time'] ?? '');
        if (! preg_match($re, $start) || ! preg_match($re, $end)) {
            throw ValidationException::withMessages(['start_time' => __('time_policy.hours_required')]);
        }
        $break = max(0, (int) ($h['break_minutes'] ?? 0));
        [$sh, $sm] = array_map('intval', explode(':', $start));
        [$eh, $em] = array_map('intval', explode(':', $end));
        $span = ($eh * 60 + $em) - ($sh * 60 + $sm);
        $span = $span <= 0 ? $span + 1440 : $span;
        $worked = $span - $break;
        if ($worked <= 0) {
            throw ValidationException::withMessages(['break_minutes' => __('time_policy.break_too_long')]);
        }

        return ['start_time' => $start, 'end_time' => $end, 'break_minutes' => $break, 'worked_minutes' => $worked];
    }

    /**
     * C2.3 — a week at once (each day under the same rule, all or nothing).
     *
     * @param  list<array{date: string, kind: string, note?: ?string, start_time?: ?string, end_time?: ?string, break_minutes?: ?int}>  $days
     * @return list<DayDeclaration>
     */
    public function declareWeek(Employee $employee, array $days, ?int $declaredBy = null): array
    {
        if (count($days) < 1 || count($days) > 7) {
            throw ValidationException::withMessages(['days' => __('time_policy.week_size')]);
        }

        return DB::transaction(fn () => array_map(fn ($d) => $this->declare($employee, (string) $d['date'], (string) $d['kind'], $d['note'] ?? null,
            array_intersect_key($d, array_flip(['start_time', 'end_time', 'break_minutes'])), $declaredBy), $days));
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
