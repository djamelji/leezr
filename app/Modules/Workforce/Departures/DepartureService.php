<?php

namespace App\Modules\Workforce\Departures;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\EmploymentSituation;
use App\Modules\Workforce\Compliance\NoticeControl;
use App\Modules\Workforce\UseCases\CancelDraftContractUseCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-940 (ADR-937 P1-B) — the DATED departure of an employee and its return :
 *   schedule   decided now, effective at the end date (the person works until that day included) ;
 *   correct    / cancel  while it has not taken effect, traced (before / after, author, reason) ;
 *   applyDue   idempotent : the day after the end date, the employee leaves (status), the contract ends, the account follows
 *              the EXPLICIT access policy chosen with the departure ; never a deletion, history kept ;
 *   impacts    what other modules hold after the date (shifts, open leave, timesheets, punches) — reported, never removed ;
 *   rehire     a former employee comes back on the SAME file : new hire date, new contract, previous period kept.
 * The situation shown everywhere is derived from the dates (EmploymentSituation) : lists and counts are right even if the
 * daily application has not run yet ; `applyDue` is also triggered when a company's people are read (no silent dependency
 * on the scheduler).
 */
final class DepartureService
{
    public const KINDS = ['resignation', 'dismissal', 'conventional_break', 'end_of_fixed_term', 'trial_period_end', 'retirement', 'other'];

    public const ACCESS = ['suspend_at_exit', 'keep_until'];

    /** @param array{termination_date: string, end_kind?: string, reason: string, notified_at?: ?string, notice_decision?: ?string, access_policy?: string, access_until?: ?string} $d */
    public function schedule(Employee $employee, array $d, ?User $actor): Employee
    {
        if ($employee->status === Employee::STATUS_TERMINATED || EmploymentSituation::of($employee)['situation'] === 'former') {
            throw ValidationException::withMessages(['termination_date' => [__('departures.already_left')]]);
        }
        if ($employee->isPreparatory()) {
            throw ValidationException::withMessages(['termination_date' => [__('departures.recruit_not_started')]]);
        }
        if (($employee->metadata['departure']['status'] ?? null) === 'scheduled' && $employee->termination_date !== null) {
            throw ValidationException::withMessages(['termination_date' => [__('departures.already_scheduled')]]);
        }
        $data = $this->checked($employee, $d);

        return DB::transaction(function () use ($employee, $data, $actor) {
            $e = Employee::withoutGlobalScopes()->lockForUpdate()->findOrFail($employee->id);
            $this->lockSignatures($e); // DOC-SIGN-01 (round 2) : before the employee save records its live event
            $e->termination_date = $data['termination_date'];
            $e->metadata = array_merge((array) $e->metadata, ['departure' => $data + ['status' => 'scheduled', 'scheduled_at' => now()->toIso8601String(), 'scheduled_by' => $actor?->id]]);
            $e->save();
            $this->audit($e, 'employee.departure_scheduled', $actor, ['departure' => $data]);
            $this->settle($e->fresh(), $actor);
            $this->applyFor($e->fresh(), null, $actor); // a date already passed takes effect now (by the person who recorded it)

            return $e->fresh();
        });
    }

    public function correct(Employee $employee, array $d, ?User $actor): Employee
    {
        $before = $this->pending($employee);
        $data = $this->checked($employee, array_merge($before, (array) ($before['details'] ?? []), $d));

        return DB::transaction(function () use ($employee, $data, $before, $actor) {
            $e = Employee::withoutGlobalScopes()->lockForUpdate()->findOrFail($employee->id);
            $this->lockSignatures($e); // DOC-SIGN-01 (round 2) : before the employee save records its live event
            $e->termination_date = $data['termination_date'];
            $e->metadata = array_merge((array) $e->metadata, ['departure' => array_merge((array) ($e->metadata['departure'] ?? []), $data, ['corrected_at' => now()->toIso8601String(), 'corrected_by' => $actor?->id])]);
            $e->save();
            $this->audit($e, 'employee.departure_corrected', $actor, ['before' => $before, 'after' => $data]);
            $this->settle($e->fresh(), $actor);
            $this->applyFor($e->fresh(), null, $actor);

            return $e->fresh();
        });
    }

    public function cancel(Employee $employee, string $reason, ?User $actor): Employee
    {
        $before = $this->pending($employee);

        return DB::transaction(function () use ($employee, $reason, $before, $actor) {
            $e = Employee::withoutGlobalScopes()->lockForUpdate()->findOrFail($employee->id);
            $e->termination_date = null;
            $history = (array) ($e->metadata['departures_cancelled'] ?? []);
            $history[] = $before + ['cancelled_at' => now()->toIso8601String(), 'cancelled_by' => $actor?->id, 'cancel_reason' => $reason];
            $meta = (array) $e->metadata;
            unset($meta['departure']);
            $e->metadata = $meta + ['departures_cancelled' => $history];
            $e->save();
            $this->audit($e, 'employee.departure_cancelled', $actor, ['departure' => $before, 'reason' => $reason]);

            return $e->fresh();
        });
    }

    /**
     * Applies the departures whose end date has passed (and the access deadlines). Idempotent ; per employee, in its own
     * transaction with a row lock. @return array{applied: int, access_closed: int}
     */
    public function applyDue(?int $companyId = null, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::today())->toDateString();
        $out = ['applied' => 0, 'access_closed' => 0];
        // candidates : end date passed ; only those with something left to do are locked (a read never rewrites a done departure)
        $due = Employee::withoutGlobalScopes()->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->whereNotNull('termination_date')->whereDate('termination_date', '<', $today)->get()
            ->filter(fn (Employee $e) => self::pendingWork($e, $today))->pluck('id');
        foreach ($due as $id) {
            $r = DB::transaction(fn () => $this->applyFor(Employee::withoutGlobalScopes()->lockForUpdate()->find($id), $today));
            $out['applied'] += (int) ($r['applied'] ?? 0);
            $out['access_closed'] += (int) ($r['access_closed'] ?? 0);
        }

        return $out;
    }

    /** Something is still to apply : the exit itself, or the account closure once its date has passed. */
    private static function pendingWork(Employee $e, string $today): bool
    {
        $dep = (array) ($e->metadata['departure'] ?? []);
        if ($e->status !== Employee::STATUS_TERMINATED) {
            // ADR-944 : only a departure SCHEDULED by the dated departure flow (ADR-940) is applied — an end date on a file
            // that never went through it (legacy data, an import) is never turned into an exit on a read
            return ($dep['termination_date'] ?? null) === $e->termination_date?->toDateString() && ! \App\Core\Workforce\EmploymentSituation::awaitsFormalities($dep);
        }

        return ($dep['status'] ?? null) === 'applied' && empty($dep['access_closed_at']) && self::accessEndsOn($e) < $today;
    }

    /** Last day of operational access : the exit date, or the date explicitly kept with the departure. */
    public static function accessEndsOn(Employee $e): string
    {
        $dep = (array) ($e->metadata['departure'] ?? []);

        return ($dep['access_policy'] ?? 'suspend_at_exit') === 'keep_until' && ! empty($dep['access_until'])
            ? (string) $dep['access_until'] : $e->termination_date->toDateString();
    }

    /** @return array{applied?: bool, access_closed?: bool} */
    private function applyFor(?Employee $e, ?string $today = null, ?User $actor = null): array
    {
        $today ??= now()->toDateString();
        if (! $e || $e->termination_date === null || $e->termination_date->toDateString() >= $today) {
            return [];
        }
        $this->lockSignatures($e); // DOC-SIGN-01 (round 2) : before the first contract closed records its live events
        $out = [];
        $dep = (array) ($e->metadata['departure'] ?? []);
        if (\App\Core\Workforce\EmploymentSituation::awaitsFormalities($dep) && $e->status !== Employee::STATUS_TERMINATED) {
            return []; // L1237-13 : never applied before the approval is confirmed (the HR person records it in the departure)
        }
        if ($e->status !== Employee::STATUS_TERMINATED) {
            $e->transitionTo(Employee::STATUS_TERMINATED);
            $reason = 'Fin de collaboration : '.($dep['reason'] ?? '—');
            $this->closeContracts($e, $reason, $actor);
            $dep = $dep + ['status' => 'scheduled'];
            $dep['status'] = 'applied';
            $dep['applied_at'] = now()->toIso8601String();
            $out['applied'] = true;
            if (! empty($dep['cancel_future_shifts'])) { // ADR-941 : chosen in the assistant — done at the date, traced, never before
                $n = 0;
                foreach (\App\Core\Workforce\Shift::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
                    ->whereDate('date', '>', $e->termination_date->toDateString())->whereIn('status', ['draft', 'published'])->get() as $shift) {
                    app(\App\Modules\Workforce\UseCases\CancelShiftUseCase::class)->execute($shift, 'Départ du collaborateur');
                    $n++;
                }
                $dep['shifts_cancelled'] = $n;
            }
            $this->audit($e, 'employee.departure_applied', null, ['termination_date' => $e->termination_date->toDateString()]);
        }
        // the owner's privileges never outlive the exit : ownership goes to the successor chosen with the departure
        if (! empty($dep['owner_successor_user_id']) && empty($dep['owner_transfer'])) {
            $dep['owner_transfer'] = $this->transferOwnership($e, (int) $dep['owner_successor_user_id']);
            $out['owner_transfer'] = $dep['owner_transfer'];
        }
        // the account follows the policy chosen with the departure (default : closed at the exit date)
        if (empty($dep['access_closed_at']) && self::accessEndsOn($e) < $today) {
            $dep['access_closed_at'] = now()->toIso8601String();
            $dep['access_result'] = $this->closeAccess($e);
            $out['access_closed'] = $dep['access_result'] === 'suspended';
        }
        if ($dep !== (array) ($e->metadata['departure'] ?? []) || $e->isDirty()) {
            $e->metadata = array_merge((array) $e->metadata, ['departure' => $dep]);
            $e->save();
        }

        return $out;
    }

    /** contract in force → ended ; drafts → abandoned ; unsigned amendments → cancelled (as the former exit did, ADR-773 / 867) */
    /**
     * DOC-SIGN-01 (round 2/3) — lock order employee → signature requests → contracts → amendments → live sequence : what an
     * exit may write is locked right after the employee row, before any write that records a live event.
     */
    private function lockSignatures(Employee $e): void
    {
        \App\Modules\Workforce\Locking\WorkforceLockOrder::lockExitScope((int) $e->company_id, (int) $e->id); // r3 : employee → requests → contracts → amendments
    }

    /** $actor : the HR person whose action applies the exit now ; null when the daily run applies it at its date (system). */
    private function closeContracts(Employee $e, string $reason, ?User $actor = null): void
    {
        foreach (EmploymentContract::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereIn('status', [EmploymentContract::STATUS_ACTIVE, EmploymentContract::STATUS_SUSPENDED, EmploymentContract::STATUS_DRAFT])->get() as $c) {
            if ($c->status === EmploymentContract::STATUS_DRAFT) {
                app(CancelDraftContractUseCase::class)->execute($c, $actor, $reason);

                continue;
            }
            if ($c->canTransitionTo(EmploymentContract::STATUS_TERMINATED)) {
                $c->transitionTo(EmploymentContract::STATUS_TERMINATED);
                $c->end_date ??= $e->termination_date;
                $c->is_current = false;
                $c->save();
                app(\App\Modules\Workforce\Contract\Amendments\AmendmentService::class)->cancelOpenForContract($c, $reason, $actor);
            }
        }
    }

    /**
     * The departing owner hands the company over to the successor chosen with the departure (an active member). The
     * former owner keeps a NON-administrative role (then the account policy applies). A successor no longer valid
     * blocks the transfer : recorded and audited as critical for an explicit Platform decision — the departed owner's
     * operational access is closed anyway (DepartureAccess), never left active indefinitely.
     */
    private function transferOwnership(Employee $e, int $successorUserId): string
    {
        $owner = Membership::query()->where('company_id', $e->company_id)->where('user_id', $e->user_id)->lockForUpdate()->first();
        if (! $owner || ! $owner->isOwner()) {
            return 'not_owner';
        }
        $successor = Membership::query()->where('company_id', $e->company_id)->where('user_id', $successorUserId)->lockForUpdate()->first();
        if (! self::validSuccessor($owner, $successor)) {
            app(AuditLogger::class)->logCompany($e->company_id, 'company.owner_transfer_blocked', 'membership', (string) $owner->id,
                ['actorType' => 'system', 'metadata' => ['employee_id' => $e->id, 'successor_user_id' => $successorUserId], 'severity' => 'critical']);
            OwnerHandover::raiseIncident($e, $owner, $successorUserId);

            return 'blocked';
        }
        self::handOver($owner, $successor, ['employee_id' => $e->id, 'reason' => 'departure'], 'system');

        return 'transferred';
    }

    /** An active member, not suspended, not departed, other than the owner. */
    public static function validSuccessor(Membership $owner, ?Membership $successor): bool
    {
        return $successor !== null && (int) $successor->company_id === (int) $owner->company_id && ! $successor->isSuspended()
            && $successor->user_id !== $owner->user_id && DepartureAccess::state((int) $owner->company_id, (int) $successor->user_id) === null;
    }

    /** The single ownership hand-over (departure date or Platform resolution) : the former owner keeps a NON-administrative role. */
    public static function handOver(Membership $owner, Membership $successor, array $meta, string $actorType, ?int $actorId = null): void
    {
        $plain = \App\Company\RBAC\CompanyRole::where('company_id', $owner->company_id)->where('is_administrative', false)->orderBy('id')->value('id');
        $fallback = $successor->company_role_id;
        $successor->forceFill(['role' => 'owner', 'company_role_id' => null])->save();
        $owner->forceFill(['role' => 'user', 'company_role_id' => $plain ?? $fallback])->save();
        app(AuditLogger::class)->logCompany($owner->company_id, 'company.owner_transferred', 'membership', (string) $successor->id,
            ['actorType' => $actorType, 'actorId' => $actorId, 'metadata' => $meta + ['from_user_id' => $owner->user_id, 'to_user_id' => $successor->user_id], 'severity' => 'warning']);
    }

    /** Whether a user's access to a company has ENTIRELY ended because of a departure (no write). */
    public static function accessEnded(int $companyId, int $userId, ?string $today = null): bool
    {
        return DepartureAccess::state($companyId, $userId, $today) === 'ended';
    }

    /** the operational access of the employee's own account ends ; never an owner, never another person, nothing deleted */
    public function closeAccess(Employee $e): string
    {
        if (! $e->user_id) {
            return 'no_account';
        }
        $m = Membership::query()->where('company_id', $e->company_id)->where('user_id', $e->user_id)->first();
        if (! $m) {
            return 'no_account';
        }
        if ($m->role === 'owner') {
            return 'owner_transfer_pending'; // closed by DepartureAccess at each request until a Platform decision
        }
        if ($m->isSuspended()) {
            return 'already_suspended';
        }
        $m->forceFill(['suspended_at' => now(), 'suspended_by' => null, 'suspension_reason' => 'departure:'.$e->id])->save();
        app(AuditLogger::class)->logCompany($e->company_id, \App\Core\Audit\AuditAction::MEMBER_SUSPENDED, 'membership', (string) $m->id,
            ['metadata' => ['reason' => 'departure', 'employee_id' => $e->id], 'severity' => 'warning']);

        return 'suspended';
    }

    /** What other modules still hold for the person after the given end date — reported for regularisation, never removed. */
    public function impacts(Employee $e, ?string $date = null): array
    {
        $date ??= $e->termination_date?->toDateString() ?? now()->toDateString();
        $shifts = \App\Core\Workforce\Shift::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereDate('date', '>', $date)->where('status', '!=', 'cancelled')->orderBy('date')->get(['id', 'date', 'start_at', 'end_at']);
        $leave = \App\Core\Workforce\LeaveRequest::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereIn('status', ['pending', 'approved'])->whereDate('date_to', '>', $date)->get(['id', 'date_from', 'date_to', 'status']);
        $timesheets = \App\Core\Workforce\TimesheetPeriod::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereNotIn('status', ['approved', 'locked'])->count();
        $open = \App\Core\Workforce\TimeEntry::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)->whereNull('clock_out')->count();
        // ADR-945 : time recorded after the exit date (a departure dated in the past) — shown for regularisation, never removed
        $timeAfter = \App\Core\Workforce\TimeEntry::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)->whereDate('clock_in', '>', $date)->count();
        $m = $e->user_id ? Membership::query()->where('company_id', $e->company_id)->where('user_id', $e->user_id)->first() : null;

        return ['date' => $date,
            'shifts_after' => ['count' => $shifts->count(), 'items' => $shifts->take(10)->map(fn ($s) => ['id' => $s->id, 'date' => $s->date->toDateString()])->values()->all()],
            'leave_after' => ['count' => $leave->count(), 'pending' => $leave->where('status', 'pending')->count()],
            'timesheets_open' => $timesheets, 'open_punches' => $open, 'time_after' => $timeAfter,
            'account' => $m ? ($m->role === 'owner' ? 'owner' : ($m->isSuspended() ? 'suspended' : 'active')) : 'none'];
    }

    /** @param array{hire_date: string, contract_type: string, work_model_key?: string, weekly_hours?: ?float, end_date?: ?string} $d */
    public function rehire(Employee $employee, array $d, ?User $actor): Employee
    {
        if (EmploymentSituation::of($employee)['situation'] !== 'former') {
            throw ValidationException::withMessages(['hire_date' => [__('departures.not_former')]]);
        }
        // r3 : atomic — the passed exit is applied in ONE transaction, employee row locked first (as applyDue)
        DB::transaction(fn () => $this->applyFor(Employee::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('id', $employee->id)->lockForUpdate()->first(), null, $actor)); // a passed departure not applied yet is applied first (contract closed, history right)
        $employee->refresh();
        if ($employee->termination_date && $d['hire_date'] <= $employee->termination_date->toDateString()) {
            throw ValidationException::withMessages(['hire_date' => [__('departures.rehire_after_exit', ['date' => $employee->termination_date->isoFormat('L')])]]);
        }

        return DB::transaction(function () use ($employee, $d, $actor) {
            $e = Employee::withoutGlobalScopes()->lockForUpdate()->findOrFail($employee->id);
            $history = (array) ($e->metadata['employment_history'] ?? []);
            $history[] = ['hire_date' => $e->hire_date?->toDateString(), 'termination_date' => $e->termination_date?->toDateString(), 'departure' => $e->metadata['departure'] ?? null];
            $meta = (array) $e->metadata;
            unset($meta['departure']);
            $e->metadata = $meta + ['employment_history' => $history];
            $e->hire_date = $d['hire_date'];
            $e->termination_date = null;
            $e->transitionTo(Employee::STATUS_ACTIVE); // a future hire date shows « arrival » (derived situation)
            $e->save();
            $contract = app(\App\Modules\Workforce\UseCases\CreateContractUseCase::class)->execute($e, $d['contract_type'], $d['work_model_key'] ?? 'horaire', $d['hire_date'],
                array_key_exists('weekly_hours', $d) ? $d['weekly_hours'] : 35.0, $d['end_date'] ?? null);
            $access = 'unchanged';
            if ($e->user_id) {
                $m = Membership::query()->where('company_id', $e->company_id)->where('user_id', $e->user_id)->first();
                if ($m && $m->isSuspended() && $m->suspension_reason === 'departure:'.$e->id) { // only what the departure closed
                    $m->forceFill(['suspended_at' => null, 'suspended_by' => null, 'suspension_reason' => null])->save();
                    $access = 'restored';
                }
            }
            $this->audit($e, 'employee.rehired', $actor, ['hire_date' => $d['hire_date'], 'contract_id' => $contract->id, 'previous' => end($history), 'access' => $access]);

            return $e->fresh();
        });
    }

    private function pending(Employee $e): array
    {
        $dep = (array) ($e->metadata['departure'] ?? []);
        if (($dep['status'] ?? null) !== 'scheduled' || $e->termination_date === null || $e->termination_date->toDateString() < now()->toDateString()) {
            throw ValidationException::withMessages(['termination_date' => [__('departures.not_pending')]]);
        }

        return array_intersect_key($dep, array_flip(['termination_date', 'end_kind', 'reason', 'notified_at', 'notice_decision', 'access_policy', 'access_until', 'owner_successor_user_id', 'details', 'cancel_future_shifts']));
    }

    private function checked(Employee $e, array $d): array
    {
        $date = (string) ($d['termination_date'] ?? '');
        if ($date === '' || ($e->hire_date && $date < $e->hire_date->toDateString())) {
            throw ValidationException::withMessages(['termination_date' => [__('departures.date_required')]]);
        }
        $kind = in_array($d['end_kind'] ?? 'other', self::KINDS, true) ? ($d['end_kind'] ?? 'other') : 'other';
        $prep = DeparturePreparation::details($e, $kind, $d, $date); // ADR-941 : the dated facts of the motif
        if (! empty($prep['details']['notified_at'])) {
            $d['notified_at'] = $prep['details']['notified_at'];
        }
        // ADR-928 : notice for resignation / dismissal ; a shorter end needs an explicit decision
        $noticeKind = in_array($kind, ['resignation', 'dismissal'], true) ? $kind : 'other';
        $n = NoticeControl::assess($e, $noticeKind, $d['notified_at'] ?? null, $date);
        if ($n['shortened'] && ! in_array($d['notice_decision'] ?? null, NoticeControl::DECISIONS, true)) {
            throw ValidationException::withMessages(['termination_date' => [__('contracts.notice_shortened', ['date' => $n['required_end']])]]);
        }
        $policy = in_array($d['access_policy'] ?? null, self::ACCESS, true) ? $d['access_policy'] : 'suspend_at_exit';
        if ($policy === 'keep_until' && (empty($d['access_until']) || $d['access_until'] < $date)) {
            throw ValidationException::withMessages(['access_until' => [__('departures.access_until_after_exit')]]);
        }
        $successor = null;
        $m = $e->user_id ? Membership::query()->where('company_id', $e->company_id)->where('user_id', $e->user_id)->first() : null;
        if ($m && $m->isOwner()) {
            $successor = (int) ($d['owner_successor_user_id'] ?? 0);
            $ok = $successor && $successor !== (int) $e->user_id && Membership::query()->where('company_id', $e->company_id)->where('user_id', $successor)->whereNull('suspended_at')->exists();
            if (! $ok) {
                throw ValidationException::withMessages(['owner_successor_user_id' => [__('departures.owner_successor_required')]]);
            }
        }
        if (trim((string) ($d['reason'] ?? '')) === '') {
            throw ValidationException::withMessages(['reason' => [__('validation.required', ['attribute' => 'reason'])]]);
        }

        return ['termination_date' => $date, 'end_kind' => $kind, 'reason' => trim((string) $d['reason']), 'notified_at' => $d['notified_at'] ?? null,
            'notice_decision' => $d['notice_decision'] ?? null, 'notice' => $n['status'] !== 'not_applicable' ? array_intersect_key($n, array_flip(['required_end', 'required_months', 'required_days', 'shortened', 'status'])) : null,
            'access_policy' => $policy, 'access_until' => $policy === 'keep_until' ? $d['access_until'] : null, 'owner_successor_user_id' => $successor,
            'details' => $prep['details'], 'validations' => $prep['validations'], 'cancel_future_shifts' => (bool) ($d['cancel_future_shifts'] ?? false)];
    }

    /** ADR-942 — the settlement is (re)computed with the departure ; validated items are never recomputed */
    private function settle(Employee $e, ?User $actor): void
    {
        $company = \App\Core\Models\Company::find($e->company_id);
        if ($company) {
            app(Settlement\ExitSettlementService::class)->refresh($company, $e, $actor);
        }
    }

    private function audit(Employee $e, string $action, ?User $actor, array $meta): void
    {
        app(AuditLogger::class)->logCompany($e->company_id, $action, 'employee', (string) $e->id,
            ['actorId' => $actor?->id, 'actorType' => $actor ? 'user' : 'system', 'metadata' => $meta + ['category' => 'workforce.employee']]);
    }
}
