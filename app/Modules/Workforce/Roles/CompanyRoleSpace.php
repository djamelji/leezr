<?php

namespace App\Modules\Workforce\Roles;

use App\Company\RBAC\CompanyRole;
use App\Company\RBAC\MembershipPermissionAdjustment;
use App\Company\RBAC\MembershipSecurityPolicy;
use App\Core\Audit\AuditLogger;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRole;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Realtime\PublishesRealtimeEvents;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\JobRoleAccess;
use App\Modules\Workforce\Contract\SmartContract;
use App\Modules\Workforce\Requirements\RequirementConfigService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * MF-5 — the company's ONE « Rôles » space. A professional role is a job (poste) with its MAIN access (company role) ;
 * an administrative role is an access held without a job. The job ↔ access link is canonical, descriptive, and the
 * default access of a NEW account for that job : it never rewrites anyone's current access (effective permissions
 * stay on memberships + individual exceptions). Customising an access shared by several jobs is done on a copy made
 * for this job, so the other jobs never change silently.
 */
final class CompanyRoleSpace
{
    use PublishesRealtimeEvents;

    // ── Proposals and links ─────────────────────────────────────────────────

    /** The access the trade recommends for this job (its function's main access), as a company role, if any. */
    public static function recommendedFor(Company $company, JobRole $job, ?Collection $roles = null): ?CompanyRole
    {
        $roles ??= CompanyRole::where('company_id', $company->id)->get();
        $key = null;
        if ($job->preset_item_key && $company->jobdomain_key) {
            $jd = Jobdomain::where('key', $company->jobdomain_key)->first();
            $key = $jd ? JobdomainRole::where('jobdomain_id', $jd->id)->where('function_key', $job->preset_item_key)->where('access_link', 'confirmed')->value('access_role_key') : null;
        }
        $key ??= is_array($job->metadata) ? ($job->metadata['access_role'] ?? null) : null;

        return $key ? $roles->firstWhere('key', $key) : null;
    }

    /** The access most of the job's people already have (strict majority), if any. */
    public static function observedFor(Company $company, JobRole $job): ?int
    {
        $roleIds = Membership::where('memberships.company_id', $company->id)
            ->join('workforce_employees as e', fn ($j) => $j->on('e.user_id', '=', 'memberships.user_id')->on('e.company_id', '=', 'memberships.company_id'))
            ->where('e.job_role_id', $job->id)->where('e.status', '!=', Employee::STATUS_TERMINATED)
            ->whereNotNull('memberships.company_role_id')->where('memberships.role', '!=', 'owner')
            ->pluck('memberships.company_role_id');
        if ($roleIds->isEmpty()) {
            return null;
        }
        $counts = $roleIds->countBy();
        $top = $counts->sortDesc()->keys()->first();

        return $counts[$top] * 2 > $roleIds->count() ? (int) $top : null;
    }

    /**
     * Links every job of the company that has none to the access its trade recommends.
     * Changes no membership, no permission. Idempotent. Returns the links created.
     *
     * @return list<array{job_role_id:int, company_role_id:int, source:string}>
     */
    public static function linkMissing(Company $company, bool $dryRun = false): array
    {
        $roles = CompanyRole::where('company_id', $company->id)->get();
        $linked = JobRoleAccess::withoutCompanyScope()->where('company_id', $company->id)->pluck('job_role_id')->flip();
        $out = [];
        foreach (JobRole::withoutCompanyScope()->where('company_id', $company->id)->orderBy('id')->get() as $job) {
            if ($linked->has($job->id)) {
                continue;
            }
            // only the trade's recommendation is linked automatically ; what most of its people hold stays a PROPOSAL
            // on the role sheet, confirmed by a person (a majority can be an accident of history)
            $rec = self::recommendedFor($company, $job, $roles);
            if (! $rec) {
                continue;
            }
            $out[] = ['job_role_id' => $job->id, 'company_role_id' => (int) $rec->id, 'source' => 'recommended'];
            if (! $dryRun) {
                JobRoleAccess::withoutCompanyScope()->create(['company_id' => $company->id] + end($out));
            }
        }

        return $out;
    }

    /** The main access of a job, if linked. */
    public static function mainAccessOf(Company $company, ?int $jobRoleId): ?CompanyRole
    {
        if (! $jobRoleId) {
            return null;
        }
        $link = JobRoleAccess::withoutCompanyScope()->where('company_id', $company->id)->where('job_role_id', $jobRoleId)->first();

        return $link ? CompanyRole::where('company_id', $company->id)->find($link->company_role_id) : null;
    }

    // ── Reading ─────────────────────────────────────────────────────────────

    /** @param bool $withAccess the viewer may see accesses (roles.view) ; a team manager only sees the jobs */
    public function list(Company $company, bool $withAccess = true): array
    {
        $roles = CompanyRole::where('company_id', $company->id)->withCount(['memberships', 'permissions'])->get()->keyBy('id');
        $links = JobRoleAccess::withoutCompanyScope()->where('company_id', $company->id)->get()->keyBy('job_role_id');
        $jobs = JobRole::withoutCompanyScope()->where('company_id', $company->id)->with('department:id,name')->orderBy('title')->get();
        $people = Employee::withoutCompanyScope()->where('company_id', $company->id)->where('status', '!=', Employee::STATUS_TERMINATED)
            ->whereNotNull('job_role_id')->get(['id', 'job_role_id', 'user_id']);
        $memberRole = Membership::where('company_id', $company->id)->pluck('company_role_id', 'user_id');
        $jobsPerRole = $links->countBy('company_role_id');

        $professional = $jobs->map(function (JobRole $job) use ($roles, $links, $people, $memberRole, $jobsPerRole) {
            $link = $links->get($job->id);
            $access = $link ? $roles->get($link->company_role_id) : null;
            $mine = $people->where('job_role_id', $job->id);
            $withAccount = $mine->filter(fn ($e) => $e->user_id && $memberRole->has($e->user_id));

            return [
                'type' => 'job', 'id' => $job->id, 'title' => $job->title, 'department' => $job->department?->name, 'level' => $job->level,
                'people' => $mine->count(),
                'access' => $access ? ['id' => $access->id, 'name' => $access->name, 'is_administrative' => (bool) $access->is_administrative,
                    'source' => $link->source, 'shared' => (int) ($jobsPerRole[$access->id] ?? 1) > 1] : null,
                'different_access' => $access ? $withAccount->filter(fn ($e) => (int) $memberRole[$e->user_id] !== (int) $access->id)->count() : 0,
            ];
        })->values()->all();

        $linkedRoleIds = $links->pluck('company_role_id')->unique()->flip();
        $administrative = $roles->filter(fn ($r) => ! $linkedRoleIds->has($r->id) && $r->key !== 'owner')
            ->sortBy('name')->map(fn ($r) => ['type' => 'access', 'id' => $r->id, 'title' => $r->name,
                'is_administrative' => (bool) $r->is_administrative, 'people' => (int) $r->memberships_count, 'rights' => (int) $r->permissions_count])
            ->values()->all();

        if (! $withAccess) {
            return ['professional' => array_map(fn ($r) => ['access' => null, 'different_access' => 0] + $r, $professional), 'access_only' => [], 'accesses' => [], 'can_see_access' => false];
        }

        return ['can_see_access' => true, 'professional' => $professional, 'access_only' => $administrative,
            'accesses' => $roles->filter(fn ($r) => $r->key !== 'owner')->sortBy('name')->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'is_administrative' => (bool) $r->is_administrative])->values()->all()];
    }

    public function jobSheet(Company $company, int $jobId): array
    {
        $job = JobRole::withoutCompanyScope()->where('company_id', $company->id)->with('department:id,name')->findOrFail($jobId);
        $link = JobRoleAccess::withoutCompanyScope()->where('company_id', $company->id)->where('job_role_id', $job->id)->first();
        $access = $link ? CompanyRole::where('company_id', $company->id)->withCount('permissions')->find($link->company_role_id) : null;
        $roles = CompanyRole::where('company_id', $company->id)->get();
        $proposal = $access ? null : (self::recommendedFor($company, $job, $roles) ?? (($o = self::observedFor($company, $job)) ? $roles->firstWhere('id', $o) : null));

        $people = Employee::withoutCompanyScope()->where('company_id', $company->id)->where('job_role_id', $job->id)
            ->where('status', '!=', Employee::STATUS_TERMINATED)->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'user_id']);
        $members = Membership::where('company_id', $company->id)->whereIn('user_id', $people->pluck('user_id')->filter())->with('companyRole:id,name')->get()->keyBy('user_id');
        $exceptions = MembershipPermissionAdjustment::query()->where('company_id', $company->id)->current()
            ->whereIn('membership_id', $members->pluck('id'))->get()->countBy('membership_id');

        $sharedWith = $access ? JobRoleAccess::withoutCompanyScope()->where('company_id', $company->id)->where('company_role_id', $access->id)
            ->where('job_role_id', '!=', $job->id)->with('jobRole:id,title')->get()->pluck('jobRole.title')->filter()->values()->all() : [];
        $otherHolders = $access ? Membership::where('company_id', $company->id)->where('company_role_id', $access->id)
            ->whereNotIn('user_id', $people->pluck('user_id')->filter())->count() : 0;

        $contract = SmartContract::templateFor($company, $job);
        $requirements = \App\Core\Modules\ModuleGate::isActive($company, 'workforce') ? (new RequirementConfigService($company))->state("job_role:{$job->id}") : null;

        return [
            'job' => ['id' => $job->id, 'title' => $job->title, 'department' => $job->department?->name],
            'access' => $access ? ['id' => $access->id, 'name' => $access->name, 'is_administrative' => (bool) $access->is_administrative,
                'rights' => (int) $access->permissions_count, 'source' => $link->source,
                'shared_with' => $sharedWith, 'other_holders' => $otherHolders] : null,
            'proposal' => $proposal ? ['id' => $proposal->id, 'name' => $proposal->name, 'is_administrative' => (bool) $proposal->is_administrative] : null,
            'people' => $people->map(function ($e) use ($members, $exceptions, $access) {
                $m = $e->user_id ? $members->get($e->user_id) : null;

                return ['employee_id' => $e->id, 'name' => trim($e->first_name.' '.$e->last_name),
                    'membership_id' => $m?->id, 'access' => $m?->companyRole ? ['id' => $m->companyRole->id, 'name' => $m->companyRole->name] : null,
                    'is_owner' => $m?->role === 'owner',
                    'differs' => $m && $access && $m->role !== 'owner' && (int) $m->company_role_id !== (int) $access->id,
                    'exceptions' => $m ? (int) ($exceptions[$m->id] ?? 0) : 0];
            })->values()->all(),
            'requirements' => $requirements ? [
                'fields' => collect($requirements['fields'])->whereIn('state', ['required', 'optional'])->pluck('label')->values()->all(),
                'documents' => collect($requirements['documents'])->whereIn('state', ['required', 'optional'])->pluck('label')->values()->all(),
            ] : null,
            'contract' => $contract ? ['id' => $contract['template']->id, 'name' => $contract['template']->name, 'code' => $contract['template']->code,
                'personalised' => $contract['personalised'], 'platform_newer' => $contract['platform_newer']] : null,
            // MF-5 — the company's own choice (null : the trade's association applies)
            'contract_choice' => $job->contract_template_code,
        ];
    }

    public function accessSheet(Company $company, int $roleId): array
    {
        $role = CompanyRole::where('company_id', $company->id)->withCount('permissions')->findOrFail($roleId);
        abort_if($role->key === 'owner', 404);
        $members = Membership::where('company_id', $company->id)->where('company_role_id', $role->id)->with('user:id,first_name,last_name,email')->get();
        $exceptions = MembershipPermissionAdjustment::query()->where('company_id', $company->id)->current()->whereIn('membership_id', $members->pluck('id'))->get()->countBy('membership_id');

        return [
            'access' => ['id' => $role->id, 'name' => $role->name, 'is_administrative' => (bool) $role->is_administrative, 'rights' => (int) $role->permissions_count],
            'people' => $members->map(fn ($m) => ['membership_id' => $m->id, 'name' => trim(($m->user?->first_name ?? '').' '.($m->user?->last_name ?? '')) ?: $m->user?->email,
                'exceptions' => (int) ($exceptions[$m->id] ?? 0)])->values()->all(),
        ];
    }

    // ── Writing ─────────────────────────────────────────────────────────────

    /** Chooses the main access of a job. Nobody's current access changes. */
    public function link(Company $company, int $jobId, int $roleId, User $actor): array
    {
        $job = JobRole::withoutCompanyScope()->where('company_id', $company->id)->findOrFail($jobId);
        $role = CompanyRole::where('company_id', $company->id)->findOrFail($roleId);
        $this->assertAdministrator($company, $actor);
        abort_if($role->key === 'owner', 422, 'owner');

        $before = JobRoleAccess::withoutCompanyScope()->where('company_id', $company->id)->where('job_role_id', $job->id)->value('company_role_id');
        JobRoleAccess::withoutCompanyScope()->updateOrCreate(['job_role_id' => $job->id],
            ['company_id' => $company->id, 'company_role_id' => $role->id, 'source' => 'chosen', 'linked_by' => $actor->id]);
        $this->changed($company, $actor, 'role.job_access_linked', $job, ['from_role_id' => $before, 'to_role_id' => $role->id]);

        return $this->jobSheet($company, $job->id);
    }

    /**
     * Customise THIS job's access without touching the other jobs sharing it : a copy of the access (same rights)
     * becomes the job's main access and the job's people holding the shared access move to it. Effective permissions
     * are identical at the moment of the copy ; later edits of the copy affect this job only.
     */
    public function separate(Company $company, int $jobId, User $actor): array
    {
        $job = JobRole::withoutCompanyScope()->where('company_id', $company->id)->findOrFail($jobId);
        $this->assertAdministrator($company, $actor);
        $link = JobRoleAccess::withoutCompanyScope()->where('company_id', $company->id)->where('job_role_id', $job->id)->firstOrFail();
        $shared = CompanyRole::where('company_id', $company->id)->with('permissions')->findOrFail($link->company_role_id);
        $keys = $shared->permissions->pluck('key')->all();

        $draft = new CompanyRole(['company_id' => $company->id, 'is_administrative' => $shared->is_administrative]);
        MembershipSecurityPolicy::assertCanChangeRolePermissions($company, $draft, $keys, [], $actor);

        $moved = [];
        $refused = [];
        DB::transaction(function () use ($company, $job, $link, $shared, $actor, &$moved, &$refused, &$copy) {
            $base = \Illuminate\Support\Str::slug($shared->key.'_'.$job->title, '_');
            $key = $base;
            for ($i = 2; CompanyRole::where('company_id', $company->id)->where('key', $key)->exists(); $i++) {
                $key = "{$base}_{$i}";
            }
            $copy = CompanyRole::create(['company_id' => $company->id, 'key' => mb_substr($key, 0, 60), 'name' => mb_substr($job->title, 0, 100),
                'is_administrative' => $shared->is_administrative, 'archetype' => $shared->archetype,
                'field_config' => $shared->field_config, 'doc_config' => $shared->doc_config]);
            $copy->permissions()->sync($shared->permissions->pluck('id')->all());
            $link->update(['company_role_id' => $copy->id, 'source' => 'chosen', 'linked_by' => $actor->id]);

            $userIds = Employee::withoutCompanyScope()->where('company_id', $company->id)->where('job_role_id', $job->id)
                ->where('status', '!=', Employee::STATUS_TERMINATED)->whereNotNull('user_id')->pluck('user_id');
            foreach (Membership::where('company_id', $company->id)->whereIn('user_id', $userIds)->where('company_role_id', $shared->id)->get() as $m) {
                try {
                    MembershipSecurityPolicy::assertCanAssignRole($company, $copy, $actor, $m);
                    $m->update(['company_role_id' => $copy->id]);
                    $moved[] = $m->id;
                } catch (ValidationException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                    $refused[] = $m->id; // e.g. the actor himself : he keeps the shared access (same rights)
                }
            }
        });
        $this->changed($company, $actor, 'role.job_access_separated', $job, ['from_role_id' => $shared->id, 'to_role_id' => $copy->id, 'moved' => $moved, 'kept' => $refused], 'warning');

        return $this->jobSheet($company, $job->id) + ['moved' => count($moved), 'kept' => count($refused)];
    }

    private function assertAdministrator(Company $company, User $actor): void
    {
        if (! MembershipSecurityPolicy::isAdministrativeActor($company, $actor)) {
            throw ValidationException::withMessages(['role' => 'Seul un administrateur de l\'entreprise configure les rôles.']);
        }
    }

    private function changed(Company $company, User $actor, string $action, JobRole $job, array $meta, string $severity = 'info'): void
    {
        app(AuditLogger::class)->logCompany($company->id, $action, 'job_role', (string) $job->id,
            ['actorId' => $actor->id, 'actorType' => 'user', 'severity' => $severity, 'metadata' => $meta + ['job' => $job->title]]);
        $this->publishDomainEvent('rbac.changed', $company->id, ['action' => 'role_space_changed', 'job_role_id' => $job->id]);
    }
}
