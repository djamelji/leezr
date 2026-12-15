<?php

namespace App\Company\RBAC;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Realtime\PublishesRealtimeEvents;
use Illuminate\Validation\ValidationException;

/**
 * MF-5 — a member's access sheet and its individual exceptions (inside the company RBAC engine, no parallel engine).
 *
 * Rules : the actor must administer access (owner or administrative member) ; tenant isolation ; never on the owner
 * (who bypasses) nor on oneself ; one can only grant or restrict what one may delegate (owner : everything) ; an
 * administration right is never granted to a member whose role is not administrative ; an end date is in the future.
 * Every change is audited and broadcast (rbac.changed : the member's menus and actions refresh).
 */
class MemberAccessAdjustments
{
    use PublishesRealtimeEvents;

    /** The effective rights of a member and where each comes from, with what the actor may still grant. */
    public function sheet(Company $company, Membership $m, User $actor): array
    {
        $this->assertSameCompany($company, $m);
        $role = $m->companyRole;
        $roleKeys = $role ? $role->effectivePermissionKeys() : [];
        $effective = $m->isOwner() ? null : $m->effectivePermissionKeys();
        $current = MembershipPermissionAdjustment::withoutGlobalScopes()->where('membership_id', $m->id)->current()->orderBy('created_at')->get();
        $active = MembershipPermissionAdjustment::withoutGlobalScopes()->where('membership_id', $m->id)->active()->pluck('id')->all();
        $keys = array_unique(array_merge($roleKeys, $current->pluck('permission_key')->all()));
        $catalog = CompanyPermission::whereIn('key', $keys)->get(['key', 'label', 'module_key', 'is_admin'])->keyBy('key');

        $rows = [];
        foreach ($keys as $key) {
            $adj = $current->firstWhere('permission_key', $key);
            $rows[] = [
                'key' => $key,
                'label' => $catalog[$key]->label ?? $key,
                'module' => $catalog[$key]->module_key ?? null,
                'from_role' => in_array($key, $roleKeys, true),
                'sensitive' => (bool) ($catalog[$key]->is_admin ?? false),
                'company_wide' => in_array($key, \App\Modules\Workforce\Security\WorkforceAccess::companyWidePermissions(), true),
                'held' => $effective === null || in_array($key, $effective, true),
                'adjustment' => $adj ? ['id' => $adj->id, 'effect' => $adj->effect, 'ends_at' => $adj->ends_at?->toIso8601String(),
                    'starts_at' => $adj->starts_at?->toIso8601String(), 'reason' => $adj->reason, 'active' => in_array($adj->id, $active, true)] : null,
            ];
        }
        usort($rows, fn ($a, $b) => [$a['module'], $a['label']] <=> [$b['module'], $b['label']]);

        $delegable = MembershipSecurityPolicy::delegablePermissions($company, $actor);
        $grantable = CompanyPermission::query()
            ->when($delegable !== null, fn ($q) => $q->whereIn('key', $delegable))
            ->when(! $role?->is_administrative, fn ($q) => $q->whereNotIn('key', MembershipPermissionAdjustment::PROTECTED))
            ->whereNotIn('key', $effective ?? [])
            ->orderBy('module_key')->orderBy('label')->get(['key', 'label', 'module_key', 'is_admin'])
            ->map(fn ($p) => ['key' => $p->key, 'label' => $p->label, 'module' => $p->module_key, 'sensitive' => (bool) $p->is_admin,
                'company_wide' => in_array($p->key, \App\Modules\Workforce\Security\WorkforceAccess::companyWidePermissions(), true)])->values()->all();

        return [
            'membership_id' => $m->id,
            'is_owner' => $m->isOwner(),
            'role' => $role ? ['id' => $role->id, 'name' => $role->name, 'is_administrative' => (bool) $role->is_administrative] : null,
            'permissions' => $rows,
            'adjusted' => $current->count(),
            'can_adjust' => $this->violation($company, $m, $actor) === null,
            'grantable' => $m->isOwner() ? [] : $grantable,
        ];
    }

    /** Grant or restrict one permission for this member (replaces a current exception on the same permission). */
    public function adjust(Company $company, Membership $m, User $actor, string $key, string $effect, ?string $until, ?string $reason, bool $confirmCompanyWide = false): array
    {
        $this->assertSameCompany($company, $m);
        $this->fail($this->violation($company, $m, $actor));
        $perm = CompanyPermission::where('key', $key)->first();
        if (! $perm || ! in_array($effect, MembershipPermissionAdjustment::EFFECTS, true)) {
            throw ValidationException::withMessages(['permission' => __('Unknown permission.')]);
        }
        $delegable = MembershipSecurityPolicy::delegablePermissions($company, $actor);
        if ($delegable !== null && ! in_array($key, $delegable, true)) {
            $this->fail('beyond_your_rights');
        }
        if ($effect === 'grant' && ! $m->companyRole?->is_administrative && in_array($key, MembershipPermissionAdjustment::PROTECTED, true)) {
            $this->fail('protected_permission');
        }
        // a right that widens the perimeter to the whole company is never granted without an explicit confirmation
        if ($effect === 'grant' && ! $confirmCompanyWide && in_array($key, \App\Modules\Workforce\Security\WorkforceAccess::companyWidePermissions(), true)) {
            throw ValidationException::withMessages(['confirm_company_wide' => "Ce droit étend le périmètre à toute l'entreprise : confirmez-le explicitement."]);
        }
        $ends = $until ? \Illuminate\Support\Carbon::parse($until) : null;
        if ($ends && $ends->lte(now())) {
            throw ValidationException::withMessages(['until' => __('The end date must be in the future.')]);
        }

        MembershipPermissionAdjustment::withoutGlobalScopes()->where('membership_id', $m->id)->where('permission_key', $key)->current()
            ->update(['revoked_at' => now(), 'revoked_by' => $actor->id]);
        $adj = MembershipPermissionAdjustment::withoutGlobalScopes()->create(['company_id' => $company->id, 'membership_id' => $m->id,
            'permission_key' => $key, 'effect' => $effect, 'ends_at' => $ends, 'reason' => $reason, 'created_by' => $actor->id]);
        $this->changed($company, $m, $actor, 'member.access_'.$effect, ['permission' => $key, 'until' => $ends?->toIso8601String(), 'reason' => $reason, 'adjustment_id' => $adj->id],
            $effect === 'grant' && ($perm->is_admin || in_array($key, \App\Modules\Workforce\Security\WorkforceAccess::companyWidePermissions(), true)) ? 'warning' : 'info');

        return $this->sheet($company, $m->fresh(), $actor);
    }

    /** Back to the role : the exception is revoked (kept in history). */
    public function revoke(Company $company, Membership $m, User $actor, int $adjustmentId): array
    {
        $this->assertSameCompany($company, $m);
        $this->fail($this->violation($company, $m, $actor));
        $adj = MembershipPermissionAdjustment::withoutGlobalScopes()->where('membership_id', $m->id)->whereNull('revoked_at')->findOrFail($adjustmentId);
        $delegable = MembershipSecurityPolicy::delegablePermissions($company, $actor);
        if ($delegable !== null && ! in_array($adj->permission_key, $delegable, true)) {
            $this->fail('beyond_your_rights');
        }
        $adj->update(['revoked_at' => now(), 'revoked_by' => $actor->id]);
        $this->changed($company, $m, $actor, 'member.access_reset', ['permission' => $adj->permission_key, 'effect' => $adj->effect, 'adjustment_id' => $adj->id]);

        return $this->sheet($company, $m->fresh(), $actor);
    }

    /** Ended exceptions not yet announced : audited and broadcast once (the server already stopped honouring them). */
    public function announceExpired(): int
    {
        $n = 0;
        MembershipPermissionAdjustment::withoutGlobalScopes()->whereNull('revoked_at')->whereNull('expiry_notified_at')
            ->whereNotNull('ends_at')->where('ends_at', '<=', now())->with('membership')->chunkById(200, function ($rows) use (&$n) {
                foreach ($rows as $adj) {
                    $adj->update(['expiry_notified_at' => now()]);
                    app(AuditLogger::class)->logCompany($adj->company_id, 'member.access_expired', 'membership', (string) $adj->membership_id,
                        ['actorId' => null, 'actorType' => 'system', 'metadata' => ['permission' => $adj->permission_key, 'effect' => $adj->effect]]);
                    $this->publishDomainEvent('rbac.changed', $adj->company_id, ['action' => 'member_access_expired', 'user_id' => $adj->membership?->user_id]);
                    $n++;
                }
            });

        return $n;
    }

    private function violation(Company $company, Membership $m, User $actor): ?string
    {
        if ($m->isOwner()) {
            return 'protected_role';
        }
        if ((int) $m->user_id === (int) $actor->id) {
            return 'own_access';
        }
        if (! MembershipSecurityPolicy::isAdministrativeActor($company, $actor)) {
            return 'beyond_your_rights';
        }

        return null;
    }

    private function fail(?string $code): void
    {
        if ($code !== null) {
            $msg = match ($code) {
                'own_access' => 'Vous ne pouvez pas modifier vos propres accès.',
                'protected_permission' => "Ce droit relève de l'administration de l'entreprise : il passe par un rôle d'administration.",
                default => MembershipSecurityPolicy::VIOLATION_MESSAGES[$code] ?? $code,
            };
            throw ValidationException::withMessages(['access' => $msg]);
        }
    }

    private function assertSameCompany(Company $company, Membership $m): void
    {
        abort_unless((int) $m->company_id === (int) $company->id, 404);
    }

    private function changed(Company $company, Membership $m, User $actor, string $action, array $meta, string $severity = 'info'): void
    {
        app(AuditLogger::class)->logCompany($company->id, $action, 'membership', (string) $m->id,
            ['actorId' => $actor->id, 'actorType' => 'user', 'severity' => $severity, 'metadata' => $meta + ['user_id' => $m->user_id]]);
        $this->publishDomainEvent('rbac.changed', $company->id, ['action' => 'member_access_adjusted', 'user_id' => $m->user_id]);
    }
}
