<?php

namespace App\Modules\Workforce\Planning\Swaps;

use App\Core\Audit\AuditLogger;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\ShiftSwap;
use App\Modules\Workforce\UseCases\CreateReplacementShiftUseCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ADR-869 — employee shift give-away / exchange, end to end:
 *   propose (requester, own future published shift) → accept / decline (the colleague) → approve / reject (a manager
 *   with the planning authority over BOTH employees) → applied through the replacement engine.
 * Guarantees: only eligible colleagues are proposed; one open request per shift; each shift version is frozen at
 * proposal and re-checked under lock at application (a shift changed meanwhile → needs_review, never applied);
 * every planning invariant is re-validated by CreateShiftUseCase / PublishShiftsUseCase (contract, leave, double
 * booking, rules); the original published shifts are never edited nor deleted.
 */
final class ShiftSwapService
{
    public function propose(Employee $requester, Shift $shift, string $type, Employee $target, ?Shift $targetShift, ?string $message): ShiftSwap
    {
        return DB::transaction(function () use ($requester, $shift, $type, $target, $targetShift, $message) {
            $shift = $this->lockShift($shift);
            $this->assertOwnFuturePublished($shift, $requester);
            if (! in_array($type, ['give', 'swap'], true)) {
                throw new SwapException(__('swaps.unknown_type'));
            }
            if ((int) $target->company_id !== (int) $requester->company_id || (int) $target->id === (int) $requester->id || $target->status !== 'active') {
                throw new SwapException(__('swaps.target_invalid'));
            }
            if ($type === 'swap') {
                if (! $targetShift) {
                    throw new SwapException(__('swaps.target_shift_required'));
                }
                $targetShift = $this->lockShift($targetShift);
                $this->assertOwnFuturePublished($targetShift, $target);
            } else {
                $targetShift = null;
                if (! $this->isFree($target, $shift)) {
                    throw new SwapException(__('swaps.target_not_available'));
                }
            }
            $open = ShiftSwap::withoutGlobalScopes()->where('company_id', $requester->company_id)->whereIn('status', ShiftSwap::OPEN)
                ->where(fn ($q) => $q->whereIn('shift_id', array_filter([$shift->id, $targetShift?->id]))->orWhereIn('target_shift_id', array_filter([$shift->id, $targetShift?->id])))->exists();
            if ($open) {
                throw new SwapException(__('swaps.already_open'));
            }

            $swap = ShiftSwap::withoutGlobalScopes()->create([
                'company_id' => $requester->company_id, 'type' => $type, 'shift_id' => $shift->id, 'shift_version' => (int) $shift->lock_version,
                'requester_employee_id' => $requester->id, 'target_employee_id' => $target->id,
                'target_shift_id' => $targetShift?->id, 'target_shift_version' => $targetShift ? (int) $targetShift->lock_version : null,
                'status' => 'proposed', 'message' => $message, 'lock_version' => 0,
            ]);
            $this->audit($swap, 'proposed');
            DB::afterCommit(fn () => $this->notify($swap));

            return $swap;
        });
    }

    /** Colleague's answer. */
    public function respond(ShiftSwap $swap, Employee $colleague, bool $accept, int $expectedVersion): ShiftSwap
    {
        return $this->transition($swap, $expectedVersion, function (ShiftSwap $s) use ($colleague, $accept) {
            if ((int) $s->target_employee_id !== (int) $colleague->id) {
                throw new SwapException(__('swaps.not_yours'));
            }
            $this->assertStatus($s, ['proposed']);
            $s->forceFill($accept ? ['status' => 'accepted', 'accepted_at' => now()] : ['status' => 'declined', 'decided_at' => now()]);
        }, $accept ? 'accepted' : 'declined');
    }

    public function cancel(ShiftSwap $swap, Employee $requester, int $expectedVersion): ShiftSwap
    {
        return $this->transition($swap, $expectedVersion, function (ShiftSwap $s) use ($requester) {
            if ((int) $s->requester_employee_id !== (int) $requester->id) {
                throw new SwapException(__('swaps.not_yours'));
            }
            $this->assertStatus($s, ShiftSwap::OPEN);
            $s->forceFill(['status' => 'cancelled', 'decided_at' => now()]);
        }, 'cancelled');
    }

    /** Manager decision. Approve applies the change through the replacement engine (all invariants re-validated). */
    public function decide(ShiftSwap $swap, User $manager, bool $approve, int $expectedVersion, ?string $reason = null, bool $acknowledgeUnverifiable = false): ShiftSwap
    {
        return $this->transition($swap, $expectedVersion, function (ShiftSwap $s) use ($manager, $approve, $reason, $acknowledgeUnverifiable) {
            $this->assertStatus($s, ['accepted']);
            $s->forceFill(['decided_by' => $manager->id, 'decided_at' => now(), 'decision_reason' => $reason]);
            if (! $approve) {
                $s->status = 'rejected';

                return;
            }
            $shift = $this->lockShift(Shift::withoutGlobalScopes()->where('company_id', $s->company_id)->where('id', $s->shift_id)->firstOrFail());
            $other = $s->target_shift_id ? $this->lockShift(Shift::withoutGlobalScopes()->where('company_id', $s->company_id)->where('id', $s->target_shift_id)->firstOrFail()) : null;
            if ((int) $shift->lock_version !== (int) $s->shift_version || ($other && (int) $other->lock_version !== (int) $s->target_shift_version)
                || $shift->status !== Shift::STATUS_PUBLISHED || ($other && $other->status !== Shift::STATUS_PUBLISHED)) {
                $s->status = 'needs_review'; // a manager changed a shift meanwhile: never applied on a stale state

                return;
            }
            $replace = app(CreateReplacementShiftUseCase::class);
            try {
                // C2.2.1 — a critical check not verifiable needs the manager's explicit acknowledgement, with the decision's reason
                $replace->execute($s->company_id, $shift->id, (int) $s->target_employee_id, $shift->start_at->toDateTimeString(), $shift->end_at->toDateTimeString(), $manager->id,
                    acknowledgeUnverifiable: $acknowledgeUnverifiable, complianceReason: $reason);
                if ($other) {
                    $replace->execute($s->company_id, $other->id, (int) $s->requester_employee_id, $other->start_at->toDateTimeString(), $other->end_at->toDateTimeString(), $manager->id,
                        acknowledgeUnverifiable: $acknowledgeUnverifiable, complianceReason: $reason);
                }
            } catch (\DomainException $e) {
                // C2.2.1 — an essential check not verifiable : the manager may approve again with an explicit acknowledgement
                throw new SwapException(__('swaps.invariant_refused', ['reason' => $e->getMessage()]),
                    $e instanceof \App\Modules\Workforce\Exceptions\PlanningComplianceRefused ? $e->refusal : null);
            }
            $s->status = 'applied';
        }, $approve ? 'approved' : 'rejected');
    }

    /** Colleagues free on the shift window: active, same company, no overlapping shift, no approved leave that day. */
    public function candidates(Shift $shift, Employee $requester): Collection
    {
        $busy = Shift::withoutGlobalScopes()->where('company_id', $requester->company_id)->whereNotIn('status', ['cancelled'])
            ->where('start_at', '<', $shift->end_at)->where('end_at', '>', $shift->start_at)->pluck('employee_id');
        $onLeave = LeaveRequest::withoutGlobalScopes()->where('company_id', $requester->company_id)->where('status', 'approved')
            ->whereDate('date_from', '<=', $shift->date)->whereDate('date_to', '>=', $shift->date)->pluck('employee_id');

        return Employee::withoutGlobalScopes()->where('company_id', $requester->company_id)->where('status', 'active')
            ->where('id', '!=', $requester->id)->whereNotIn('id', $busy->merge($onLeave)->unique()->all())
            ->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'job_role_id']);
    }

    // ── internals ───────────────────────────────────────────────────────

    private function transition(ShiftSwap $swap, int $expectedVersion, callable $mutate, string $action): ShiftSwap
    {
        return DB::transaction(function () use ($swap, $expectedVersion, $mutate, $action) {
            $s = ShiftSwap::withoutGlobalScopes()->where('company_id', $swap->company_id)->where('id', $swap->id)->lockForUpdate()->firstOrFail();
            if ((int) $s->lock_version !== $expectedVersion) {
                throw new \App\Core\Live\StaleVersionException($s, $expectedVersion);
            }
            $mutate($s);
            $s->save(); // lock_version incremented by HasLockVersion
            $this->audit($s, $action);
            DB::afterCommit(fn () => $this->notify($s));

            return $s;
        });
    }

    private function lockShift(Shift $shift): Shift
    {
        return Shift::withoutGlobalScopes()->where('company_id', $shift->company_id)->where('id', $shift->id)->lockForUpdate()->firstOrFail();
    }

    private function assertOwnFuturePublished(Shift $shift, Employee $owner): void
    {
        if ((int) $shift->employee_id !== (int) $owner->id || (int) $shift->company_id !== (int) $owner->company_id) {
            throw new SwapException(__('swaps.not_yours'));
        }
        if ($shift->status !== Shift::STATUS_PUBLISHED || \App\Core\Workforce\ShiftTime::hasStarted($shift)) {
            throw new SwapException(__('swaps.only_future_published'));
        }
        if (Shift::withoutGlobalScopes()->where('company_id', $shift->company_id)->where('replaces_shift_id', $shift->id)->whereNotIn('status', ['cancelled'])->exists()) {
            throw new SwapException(__('swaps.already_replaced'));
        }
    }

    private function assertStatus(ShiftSwap $s, array $allowed): void
    {
        if (! in_array($s->status, $allowed, true)) {
            throw new SwapException(__('swaps.bad_status', ['status' => __('swaps.statuses.'.$s->status)]));
        }
    }

    private function isFree(Employee $e, Shift $window): bool
    {
        return ! Shift::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)->whereNotIn('status', ['cancelled'])
            ->where('start_at', '<', $window->end_at)->where('end_at', '>', $window->start_at)->exists();
    }

    /**
     * In-app notifications (one per transition, entity-keyed so the bell resolves them together):
     * proposed → the colleague ; accepted → the planning managers covering both employees ; final → both employees.
     * A notification failure never breaks the swap.
     */
    private function notify(ShiftSwap $s): void
    {
        try {
            $company = \App\Core\Models\Company::query()->where('id', $s->company_id)->first();
            $emp = fn ($id) => Employee::withoutGlobalScopes()->where('company_id', $s->company_id)->where('id', $id)->first();
            $req = $emp($s->requester_employee_id);
            $tgt = $emp($s->target_employee_id);
            $shift = Shift::withoutGlobalScopes()->where('company_id', $s->company_id)->where('id', $s->shift_id)->first();
            $day = $shift?->date?->locale(app()->getLocale())->isoFormat('ddd D MMM').' '.$shift?->start_at?->format('H:i');
            $users = fn (array $ids) => User::whereIn('id', array_filter($ids))->get();
            $base = ['name' => trim(($req?->first_name ?? '').' '.($req?->last_name ?? '')), 'with' => trim(($tgt?->first_name ?? '').' '.($tgt?->last_name ?? '')), 'day' => $day];
            $entity = "shift_swap:{$s->id}";
            if ($s->status === 'proposed') {
                \App\Core\Notifications\NotificationDispatcher::send('workforce.shift_swap_request', $users([$tgt?->user_id]), $base + ['link' => '/company/workforce/me'], $company, null, $entity);
            } elseif ($s->status === 'accepted' && $company) {
                $managers = array_merge(
                    \App\Modules\Workforce\Live\WorkforceLive::employeeAudience($company, $s->requester_employee_id, null, false, ['domain' => 'planning']),
                    \App\Modules\Workforce\Live\WorkforceLive::employeeAudience($company, $s->target_employee_id, null, false, ['domain' => 'planning']),
                );
                $deciders = $users(array_values(array_unique($managers)))
                    ->filter(fn ($u) => $u->hasCompanyPermission($company, 'workforce.planning_publish'))
                    ->reject(fn ($u) => in_array($u->id, [$req?->user_id, $tgt?->user_id], true));
                \App\Core\Notifications\NotificationDispatcher::send('workforce.shift_swap_to_approve', $deciders, $base + ['link' => '/company/workforce/requests'], $company, null, $entity);
            } elseif (in_array($s->status, ['applied', 'rejected', 'declined', 'needs_review'], true)) {
                \App\Core\Notifications\NotificationDispatcher::resolveByEntity($entity);
                \App\Core\Notifications\NotificationDispatcher::send('workforce.shift_swap_decided', $users([$req?->user_id, $tgt?->user_id]), $base + ['outcome' => __('swaps.statuses.'.$s->status), 'link' => '/company/workforce/me'], $company, null, $entity.':'.$s->status);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function audit(ShiftSwap $s, string $action): void
    {
        try {
            app(AuditLogger::class)->logCompany($s->company_id, 'workforce.shift_swap.'.$action, 'shift_swap', (string) $s->id, [
                'diffAfter' => ['type' => $s->type, 'shift_id' => $s->shift_id, 'target_shift_id' => $s->target_shift_id, 'status' => $s->status],
            ]);
        } catch (\Throwable) {
        }
    }
}
