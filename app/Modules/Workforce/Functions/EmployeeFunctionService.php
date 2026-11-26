<?php

namespace App\Modules\Workforce\Functions;

use App\Core\Audit\AuditLogger;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\Shift;
use App\Modules\Workforce\Contract\Amendments\ContractSituation;
use Carbon\CarbonImmutable;

/**
 * Lot 2 (ADR-907) — ONE person, ONE file : the main position stays on the contract, complementary functions are added
 * (dated, permanent or temporary, suspendable, removable at a future date), never a second employee. A shift may say
 * which function is exercised ; the hours are the shift's, counted once. Requirements and tracking profiles of several
 * functions are resolved EXPLICITLY (listed per function ; the main position decides the tracking profile, a
 * different profile of a complementary function is reported, never silently applied).
 */
final class EmployeeFunctionService
{
    public function mainJobRoleId(Employee $e, string $date): ?int
    {
        $id = ContractSituation::at($e, $date)['values']['job_role_id'] ?? $e->job_role_id;

        return $id ? (int) $id : null;
    }

    /** Functions held on a day : the main position + complementary functions in force (not suspended). */
    public function heldAt(Employee $e, string $date): array
    {
        $out = [];
        if ($main = $this->mainJobRoleId($e, $date)) {
            $out[$main] = ['job_role_id' => $main, 'main' => true];
        }
        foreach ($this->query($e)->where('status', 'active')->whereDate('starts_on', '<=', $date)
            ->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', $date))->get() as $f) {
            $out[$f->job_role_id] ??= ['job_role_id' => (int) $f->job_role_id, 'main' => false, 'function_id' => $f->id];
        }

        return array_values($out);
    }

    public function assertHeld(Employee $e, int $jobRoleId, string $date): void
    {
        if (! collect($this->heldAt($e, $date))->contains('job_role_id', $jobRoleId)) {
            throw new \DomainException(__('functions.not_held', ['date' => $date]));
        }
    }

    public function assertHeldById(int $companyId, int $employeeId, ?int $jobRoleId, string $date): void
    {
        if (! $jobRoleId || ! \App\Core\System\SchemaGate::ready('functions')) {
            return;
        }
        $e = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $employeeId)->firstOrFail();
        $this->assertHeld($e, $jobRoleId, CarbonImmutable::parse($date)->toDateString());
    }

    /** @return array{given: bool, id: ?int} the function to keep / set on an updated shift ; throws when not held that day */
    public function functionForUpdate(Shift $shift, array &$validated): array
    {
        $given = array_key_exists('job_role_id', $validated);
        $id = $validated['job_role_id'] ?? null;
        if (! $given && $shift->job_role_id && (! empty($validated['employee_id']) || ! empty($validated['date']))) {
            [$given, $id] = [true, (int) $shift->job_role_id];
        }
        if ($given) {
            $this->assertHeldById((int) $shift->company_id, (int) ($validated['employee_id'] ?? $shift->employee_id), $id,
                CarbonImmutable::parse($validated['date'] ?? $shift->date)->toDateString());
        }

        unset($validated['job_role_id']); // never passed to the shift use case : set after it

        return ['given' => $given, 'id' => $id ? (int) $id : null];
    }

    /** The function exercised during a shift (null = the main position) ; the shift's hours are counted once whatever it is. */
    public function setShiftFunction(Shift $shift, ?int $jobRoleId): void
    {
        if (\App\Core\System\SchemaGate::ready('functions') && (int) $shift->job_role_id !== (int) $jobRoleId) {
            $shift->forceFill(['job_role_id' => $jobRoleId ?: null])->save();
        }
    }

    public function add(Employee $e, User $by, array $d): EmployeeFunction
    {
        $role = JobRole::withoutGlobalScopes()->where('company_id', $e->company_id)->findOrFail($d['job_role_id']);
        $from = CarbonImmutable::parse($d['starts_on'])->toDateString();
        $to = ! empty($d['ends_on']) ? CarbonImmutable::parse($d['ends_on'])->toDateString() : null;
        if ($to !== null && $to < $from) {
            throw new \DomainException(__('functions.bad_dates'));
        }
        if ($this->mainJobRoleId($e, $from) === $role->id) {
            throw new \DomainException(__('functions.is_main'));
        }
        $overlap = $this->query($e)->where('job_role_id', $role->id)->where('status', '!=', 'ended')
            ->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('starts_on', '<=', $to))->exists();
        if ($overlap) {
            throw new \DomainException(__('functions.overlap'));
        }
        $f = EmployeeFunction::withoutGlobalScopes()->create([
            'company_id' => $e->company_id, 'employee_id' => $e->id, 'job_role_id' => $role->id, 'status' => 'active', 'starts_on' => $from, 'ends_on' => $to,
            'permanent' => $to === null && ($d['permanent'] ?? true), 'allowance_cents' => isset($d['allowance']) && $d['allowance'] !== null && $d['allowance'] !== '' ? (int) round($d['allowance'] * 100) : null,
            'currency' => isset($d['allowance']) && $d['allowance'] !== null && $d['allowance'] !== '' ? strtoupper($d['currency'] ?? \App\Core\Markets\MarketCurrency::ofCompany((int) $e->company_id)) : null,
            'amendment_id' => $d['amendment_id'] ?? null, 'document_id' => $d['document_id'] ?? null, 'reason' => $d['reason'] ?? null,
            'history' => [['action' => 'added', 'date' => $from, 'at' => now()->toIso8601String(), 'by' => $by->id, 'reason' => $d['reason'] ?? null]], 'created_by' => $by->id,
        ]);
        $this->audit($f, 'workforce.function_added', $by, ['job_role' => $role->title, 'from' => $from, 'to' => $to]);

        return $f;
    }

    /** suspend (now) | resume (now) | end (at a date, possibly future : the function stays until then, history kept) */
    public function transition(EmployeeFunction $f, User $by, string $action, ?string $date, ?string $reason): EmployeeFunction
    {
        $today = now()->toDateString();
        $date = $date ? CarbonImmutable::parse($date)->toDateString() : $today;
        match ($action) {
            'suspend' => $f->status === 'active' ?: throw new \DomainException(__('functions.bad_transition')),
            'resume' => $f->status === 'suspended' ?: throw new \DomainException(__('functions.bad_transition')),
            'end' => $f->status !== 'ended' && $date >= $f->starts_on->toDateString() ?: throw new \DomainException(__('functions.bad_transition')),
        };
        if (mb_strlen(trim((string) $reason)) < 3) {
            throw new \DomainException(__('functions.reason_required'));
        }
        $values = match ($action) {
            'suspend' => ['status' => 'suspended'],
            'resume' => ['status' => 'active'],
            'end' => ['ends_on' => $date, 'permanent' => false, 'status' => $date < $today ? 'ended' : $f->status],
        };
        $f->fill($values + ['history' => array_merge($f->history ?? [], [['action' => $action, 'date' => $date, 'at' => now()->toIso8601String(), 'by' => $by->id, 'reason' => $reason]]),
            'lock_version' => $f->lock_version + 1])->save();
        $this->audit($f, 'workforce.function_'.$action, $by, ['date' => $date, 'reason' => $reason]);

        return $f;
    }

    /** The file of a person : main position, functions (with their state at today), requirements per function, conflicts. */
    public function present(Employee $e): array
    {
        $today = now()->toDateString();
        $roles = JobRole::withoutGlobalScopes()->where('company_id', $e->company_id)->get()->keyBy('id');
        $main = $this->mainJobRoleId($e, $today);
        $functions = $this->query($e)->orderByDesc('starts_on')->get()->map(function ($f) use ($today, $roles) {
            $state = $f->status === 'ended' || ($f->ends_on && $f->ends_on->toDateString() < $today) ? 'ended'
                : ($f->status === 'suspended' ? 'suspended' : ($f->starts_on->toDateString() > $today ? 'scheduled' : ($f->ends_on ? 'ending' : 'active')));

            return $f->toArray() + ['title' => $roles->get($f->job_role_id)?->title, 'state' => $state];
        })->values();
        $policies = \App\Core\Workforce\TimePolicyAssignment::withoutGlobalScopes()->where('company_id', $e->company_id)->where('scope', 'job_role')
            ->whereDate('effective_from', '<=', $today)->where(fn ($w) => $w->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))->get()->keyBy('scope_id');
        $held = collect($this->heldAt($e, $today));
        $mainPolicy = $main ? $policies->get($main)?->policy_id : null;
        $conflicts = $held->where('main', false)->filter(fn ($h) => isset($policies[$h['job_role_id']]) && $policies[$h['job_role_id']]->policy_id !== $mainPolicy)
            ->map(fn ($h) => ['job_role_id' => $h['job_role_id'], 'title' => $roles[$h['job_role_id']]?->title])->values();
        // hours planned per function this month (the shift's hours, counted once ; no function = the main position)
        $from = now()->startOfMonth()->toDateString();
        $to = now()->endOfMonth()->toDateString();
        $byFunction = Shift::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)->whereIn('status', ['draft', 'published', 'completed'])
            ->whereBetween('date', [$from, $to])->get(['job_role_id', 'start_at', 'end_at'])
            ->groupBy(fn ($s) => $s->job_role_id ?: ($main ?: 0))->map(fn ($g, $k) => ['job_role_id' => (int) $k ?: null, 'title' => $roles->get((int) $k)?->title,
                'minutes' => (int) $g->sum(fn ($s) => $s->start_at->diffInMinutes($s->end_at))])->values();

        return ['main' => $main ? ['job_role_id' => $main, 'title' => $roles->get($main)?->title] : null, 'functions' => $functions,
            'held_today' => $held->map(fn ($h) => $h + ['title' => $roles[$h['job_role_id']]?->title])->values(),
            'profile_conflicts' => $conflicts, 'planned_by_function' => $byFunction, 'requirements' => $this->requirements($e, $held->all(), $roles)];
    }

    /** Requirements of every function held, listed per function (explicit union ; nothing merged silently). */
    private function requirements(Employee $e, array $held, $roles): array
    {
        $company = \App\Core\Models\Company::withoutGlobalScopes()->find($e->company_id);
        if (! $company || ! class_exists(\App\Core\Requirements\EffectiveRequirementResolver::class)) {
            return [];
        }
        $resolver = \App\Core\Requirements\EffectiveRequirementResolver::forCompany($company);
        $out = [];
        foreach ($held as $h) {
            $role = $roles->get($h['job_role_id']);
            try {
                $items = $resolver->resolveFor(\App\Core\Requirements\EffectiveRequirementResolver::subjectForJobRole($role));
            } catch (\Throwable $x) {
                report($x);
                $items = [];
            }
            $required = array_values(array_filter($items, fn ($i) => ($i['required'] ?? false)));
            $out[] = ['job_role_id' => $h['job_role_id'], 'title' => $role?->title, 'main' => $h['main'], 'count' => count($required),
                'targets' => array_map(fn ($i) => ['kind' => $i['target_kind'] ?? null, 'id' => $i['target_id'] ?? null, 'level' => $i['level'] ?? null], $required)];
        }

        return $out;
    }

    private function query(Employee $e)
    {
        return EmployeeFunction::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id);
    }

    private function audit(EmployeeFunction $f, string $action, User $by, array $meta): void
    {
        app(AuditLogger::class)->logCompany(companyId: (int) $f->company_id, action: $action, targetType: 'employee_function', targetId: (string) $f->id,
            options: ['metadata' => $meta + ['category' => 'workforce.functions', 'employee_id' => $f->employee_id, 'job_role_id' => $f->job_role_id], 'actorId' => $by->id]);
    }
}
