<?php

namespace App\Modules\Workforce\Live;

use App\Core\Live\LiveAudience;
use App\Core\Live\LiveEvents;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContractAmendment;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\Shift;
use App\Core\Workforce\TimeEntry;
use App\Modules\Workforce\Security\WorkforceAccess;

/**
 * ADR-868 — Workforce's "live" contract (docs/bmad/leezr-workforce-6/04 §4): which domain events it emits, for whom.
 * Model observers record the events for EVERY write path (UI, API, connectors, AI tools, tasks) — no module builds
 * its own refresh mechanism. Audience = the employee's data perimeter (WorkforceAccess::employeeScopeFor) for the
 * given permission, plus the employee themself when the change concerns them.
 */
final class WorkforceLive
{
    public static function boot(): void
    {
        LiveAudience::registerScope('employee', [self::class, 'employeeAudience']);

        Shift::saved(fn (Shift $s) => self::emit($s->company_id, 'shift.'.(($s->wasRecentlyCreated && ! $s->wasChanged()) ? 'created' : 'updated'), 'shift', $s->id, $s->lock_version ?? null,
            self::scope($s->employee_id, 'planning', self: $s->status !== 'draft'), ['employee_id' => $s->employee_id, 'date' => optional($s->date)->toDateString(), 'status' => $s->status]));
        Shift::deleted(fn (Shift $s) => self::emit($s->company_id, 'shift.deleted', 'shift', $s->id, null,
            self::scope($s->employee_id, 'planning', self: $s->status !== 'draft'), ['employee_id' => $s->employee_id, 'date' => optional($s->date)->toDateString()]));

        LeaveRequest::saved(function (LeaveRequest $l) {
            // ADR-878 — an instance created then updated in the same request keeps wasRecentlyCreated: only a fresh insert (no
            // change since) is « requested », otherwise the status change is published as such.
            $type = ($l->wasRecentlyCreated && ! $l->wasChanged()) ? 'leave.requested' : ($l->wasChanged('status') ? 'leave.'.$l->status : 'leave.updated');
            $audience = self::scope($l->employee_id, 'leave', self: true);
            // ADR-878 — a decided leave changes the planning (absences, coverage): its planning managers are told too,
            // even when they do not manage leave (the planning already shows absences as a permitted projection).
            if (in_array($l->status, [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CANCELLED, LeaveRequest::STATUS_CONSUMED], true)) {
                $company = \App\Core\Models\Company::query()->where('id', $l->company_id)->first();
                $audience = $company ? ['users' => array_values(array_unique(array_merge(
                    self::employeeAudience($company, $l->employee_id, null, true, ['domain' => 'leave']),
                    self::employeeAudience($company, $l->employee_id, null, false, ['domain' => 'planning']),
                )))] : $audience;
            }
            self::emit($l->company_id, $type, 'leave_request', $l->id, $l->lock_version ?? null, $audience, ['employee_id' => $l->employee_id, 'status' => $l->status]);
        });

        TimeEntry::saved(function (TimeEntry $t) {
            $type = ($t->wasRecentlyCreated && ! $t->wasChanged()) ? 'time.clocked_in' : ($t->wasChanged('clock_out') && $t->clock_out ? 'time.clocked_out' : 'time.updated');
            self::emit($t->company_id, $type, 'time_entry', $t->id, null, self::scope($t->employee_id, 'time', self: true), ['employee_id' => $t->employee_id, 'source' => $t->source]);
        });

        Employee::updated(function (Employee $e) {
            $fields = array_values(array_diff(array_keys($e->getChanges()), ['updated_at', 'lock_version']));
            if ($fields !== []) {
                self::emit($e->company_id, 'employee.updated', 'employee', $e->id, $e->lock_version ?? null, self::scope($e->id, 'employee', self: true), ['fields' => $fields]);
            }
        });

        // ADR-873 — expense reports: the employee + the managers of the perimeter.
        \App\Core\Workforce\Expense::saved(function (\App\Core\Workforce\Expense $x) {
            self::emit($x->company_id, 'expense.'.$x->status, 'expense', $x->id, $x->lock_version, self::scope($x->employee_id, 'employee', true), []);
        });

        // ADR-870 — daily declarations (mode B): the employee + the time managers of the perimeter.
        \App\Core\Workforce\DayDeclaration::saved(function (\App\Core\Workforce\DayDeclaration $d) {
            self::emit($d->company_id, 'time.day_'.$d->status, 'day_declaration', $d->id, $d->lock_version,
                self::scope($d->employee_id, 'time', true), ['date' => $d->date?->toDateString()]);
        });

        // ADR-869 — swaps concern two employees: both of them + the planning managers of each.
        \App\Core\Workforce\ShiftSwap::saved(function (\App\Core\Workforce\ShiftSwap $sw) {
            if (! $sw->wasRecentlyCreated && ! $sw->wasChanged('status')) {
                return;
            }
            $company = \App\Core\Models\Company::query()->where('id', $sw->company_id)->first();
            $users = $company ? array_values(array_unique(array_merge(
                self::employeeAudience($company, $sw->requester_employee_id, null, true, ['domain' => 'planning']),
                self::employeeAudience($company, $sw->target_employee_id, null, true, ['domain' => 'planning']),
            ))) : [];
            self::emit($sw->company_id, 'shift_swap.'.$sw->status, 'shift_swap', $sw->id, $sw->lock_version, ['users' => $users], ['type' => $sw->type]);
        });

        \App\Modules\Workforce\Signature\Models\SignatureRequest::saved(fn ($r) => self::signatureChanged($r));

        EmploymentContractAmendment::saved(function (EmploymentContractAmendment $a) {
            if ($a->wasRecentlyCreated || $a->wasChanged('status')) {
                self::emit($a->company_id, 'contract.amendment_'.$a->status, 'contract_amendment', $a->id, $a->lock_version,
                    self::scope($a->employee_id, 'employee', self: in_array($a->status, ['to_sign', 'signed', 'effective'], true)), ['employee_id' => $a->employee_id, 'contract_id' => $a->contract_id]);
            }
        });
    }

    /**
     * DOC-SIGN-01 — a signature request that changes state (sent, signed, cancelled, expired…) or whose provider
     * cancellation state moves : `signature.<status>` / `signature.provider_cancellation`. Audience = the perimeter of the
     * employee concerned (HR / managers who see that file) + every signer with an account + the initiator — current members
     * of the company only : the employee
     * space, the employee record, the documents registry and the counters of every open session refresh at once.
     */
    public static function signatureChanged(\App\Modules\Workforce\Signature\Models\SignatureRequest $r): void
    {
        $statusChanged = ($r->wasRecentlyCreated && ! $r->wasChanged()) || $r->wasChanged('status');
        $before = json_decode((string) ($r->getRawOriginal('metadata') ?? 'null'), true)['provider_cancellation']['state'] ?? null;
        $providerChanged = ! $statusChanged && $r->wasChanged('metadata') && $before !== ($r->metadata['provider_cancellation']['state'] ?? null);
        if (! $statusChanged && ! $providerChanged) {
            return;
        }
        try {
            $company = Company::query()->where('id', $r->company_id)->first();
            if (! $company) {
                return;
            }
            $employeeId = self::signatureEmployee($r);
            $users = $employeeId ? self::employeeAudience($company, $employeeId, null, true) : [];
            foreach (\App\Modules\Workforce\Signature\Models\SignatureSigner::withoutGlobalScopes()->where('signature_request_id', $r->id)->get(['party_type', 'party_id']) as $s) {
                $uid = match ($s->party_type) {
                    'user' => $s->party_id,
                    'employee' => Employee::withoutGlobalScopes()->where('company_id', $r->company_id)->where('id', $s->party_id)->value('user_id'),
                    default => null,
                };
                if ($uid) {
                    $users[] = (int) $uid;
                }
            }
            if ($r->initiator_id) {
                $users[] = (int) $r->initiator_id;
            }
            // round 2 — a signer / initiator / employee account is told only while it is a CURRENT member of the company
            // (membership not suspended) : the user.{id} broadcast channel does not filter by company by itself.
            $users = array_values(array_unique(array_map('intval', $users)));
            $users = $users === [] ? [] : Membership::where('company_id', $r->company_id)->whereNull('suspended_at')->whereIn('user_id', $users)
                ->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $type = $statusChanged ? 'signature.'.$r->status : 'signature.provider_cancellation';
            self::emit((int) $r->company_id, $type, 'signature_request', (int) $r->id, null, ['users' => $users],
                ['document_id' => $r->generated_document_id, 'employee_id' => $employeeId, 'status' => $r->status,
                    'provider_cancellation' => $r->metadata['provider_cancellation']['state'] ?? null]);
        } catch (\Throwable $e) {
            \App\Modules\Workforce\Locking\WorkforceLockOrder::rethrowIfTransactionLost($e); // r3
            report($e);
        }
    }

    private static function signatureEmployee(\App\Modules\Workforce\Signature\Models\SignatureRequest $r): ?int
    {
        $id = (int) $r->subject_id;

        return match ($r->subject_type) {
            'employee' => $id ?: null,
            'contract' => \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('company_id', $r->company_id)->where('id', $id)->value('employee_id'),
            'contract_amendment' => EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $r->company_id)->where('id', $id)->value('employee_id'),
            'leave_request' => LeaveRequest::withoutGlobalScopes()->where('company_id', $r->company_id)->where('id', $id)->value('employee_id'),
            default => null,
        };
    }

    /** Domain → the base permission to see one's own team in that domain (the « see all » rule is WorkforceAccess::viewAllWith). */
    private const DOMAIN_BASE = ['employee' => 'workforce.view', 'planning' => 'workforce.planning_view', 'leave' => 'workforce.view', 'time' => 'workforce.timesheet_view'];

    private static function scope(?int $employeeId, string $domain, bool $self): array
    {
        return ['scope' => 'employee', 'id' => $employeeId, 'domain' => $domain, 'permission' => self::DOMAIN_BASE[$domain], 'self' => $self];
    }

    private static function emit(int $companyId, string $type, string $resType, int $resId, ?int $version, array $audience, array $payload): void
    {
        try {
            LiveEvents::record($companyId, $type, $resType, $resId, $version, $audience, $payload);
        } catch (\Throwable $e) {
            // the business write must never fail because of the live layer — unless the transaction itself is lost
            // (deadlock / lock wait / connection) : swallowing it would let the caller go on writing on a rolled-back
            // transaction (DOC-SIGN-01 r3, same rule as COM-FIX ProfileGrantedModules::rethrowIfTransactionLost)
            \App\Modules\Workforce\Locking\WorkforceLockOrder::rethrowIfTransactionLost($e);
            report($e);
        }
    }

    /**
     * @return int[] users allowed to know about this employee in this DOMAIN — exactly the controllers' rule:
     *   the domain's « see all » authority (WorkforceAccess::viewAllWith, ADR-816), otherwise the base permission
     *   limited to oneself and one's direct reports (WorkforceAccess::visibleEmployeeIds); + the employee themself.
     */
    public static function employeeAudience(Company $company, string|int|null $employeeId, ?string $permission, bool $self, array $audience = []): array
    {
        $domain = $audience['domain'] ?? 'employee';
        $base = $permission ?? self::DOMAIN_BASE[$domain] ?? 'workforce.view';
        $employee = $employeeId ? Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $employeeId)->first(['id', 'user_id', 'manager_id']) : null;
        $managerUserId = $employee?->manager_id ? Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $employee->manager_id)->value('user_id') : null;
        $users = [];
        foreach (Membership::where('company_id', $company->id)->whereNull('suspended_at')->with('user')->get() as $m) {
            $user = $m->user;
            if (! $user instanceof User) {
                continue;
            }
            $has = fn (string $p) => $user->hasCompanyPermission($company, $p);
            $all = WorkforceAccess::viewAllWith($has, $domain);
            $own = $has($base) && $employee && ((int) $employee->user_id === (int) $user->id || (int) $managerUserId === (int) $user->id);
            if ($all || $own) {
                $users[] = (int) $user->id;
            }
        }
        if ($self && $employee?->user_id) {
            $users[] = (int) $employee->user_id;
        }

        return array_values(array_unique($users));
    }
}
