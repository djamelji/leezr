<?php

namespace App\Company\RBAC;

use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class CompanyRole extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'key', 'name', 'is_system', 'is_administrative', 'archetype', 'required_tags', 'field_config', 'doc_config'];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_administrative' => 'boolean',
            'field_config' => 'array',
            'required_tags' => 'array',
            'doc_config' => 'array',
        ];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(CompanyPermission::class, 'company_role_permission');
    }

    /**
     * Get field_config entries filtered by scope.
     * Returns empty array if field_config is null (backward compat — all fields visible).
     *
     * @return array<int, array{code: string, required?: bool, visible?: bool, order?: int, group?: string}>
     */
    public function fieldConfigFor(string $scope): array
    {
        if (!$this->field_config) {
            return [];
        }

        return collect($this->field_config)
            ->filter(fn ($f) => ($f['scope'] ?? null) === $scope || !isset($f['scope']))
            ->values()
            ->toArray();
    }

    public function hasPermission(string $key): bool
    {
        // ADR-808 : a right stored on the role but still pending confirmation in its module's assistant is not honoured.
        if (in_array($key, \App\Core\Modules\Setup\PendingModuleAccess::suspendedFor($this), true)) {
            return false;
        }
        if ($this->relationLoaded('permissions')) {
            return $this->permissions->contains('key', $key);
        }

        return $this->permissions()->where('key', $key)->exists();
    }

    /** ADR-808 — the permissions really honoured (stored minus pending confirmation) : what the client receives. */
    public function effectivePermissionKeys(): array
    {
        return array_values(array_diff($this->permissions->pluck('key')->unique()->values()->all(),
            \App\Core\Modules\Setup\PendingModuleAccess::suspendedFor($this)));
    }

    /**
     * Sync permissions with structural validation.
     * Non-administrative roles cannot receive admin permissions.
     *
     * @param  array<int>  $permissionIds
     * @throws ValidationException if admin permissions assigned to non-admin role
     */
    public function syncPermissionsSafe(array $permissionIds): void
    {
        if (!$this->is_administrative && !empty($permissionIds)) {
            $adminPermissions = CompanyPermission::whereIn('id', $permissionIds)
                ->where('is_admin', true)
                ->pluck('key')
                ->toArray();

            if (!empty($adminPermissions)) {
                throw ValidationException::withMessages([
                    'permissions' => 'Non-administrative role cannot receive admin permissions: ' . implode(', ', $adminPermissions),
                ]);
            }
        }

        $this->permissions()->sync($permissionIds);
    }

    /**
     * ADR-962.67 — the BASIC access role given when someone gets access without a role being chosen : the company's
     * non-administrative « field worker » role (a system one first) whose rights are ALL personal ones (P4). Explicit,
     * never « the first non-admin role » — which may carry wide rights. None → no default : the role must be chosen.
     */
    public static function defaultAccess(int $companyId): ?self
    {
        return self::where('company_id', $companyId)->where('is_administrative', false)->where('archetype', 'field_worker')
            ->with('permissions:id,key')->orderByDesc('is_system')->orderBy('id')->get()
            ->first(fn (self $r) => $r->permissions->pluck('key')->diff(self::PERSONAL_PERMISSIONS)->isEmpty());
    }

    /**
     * ADR-962.67 (P4) — what a role given BY DEFAULT may carry : only the person's own use (preferences, help, own
     * deliveries, own requests). Explicit allow-list, never a prefix exclusion ; a role carrying anything else
     * (members, settings, roles, billing, team-wide workforce…) is never preselected — the role is then chosen.
     */
    public const PERSONAL_PERMISSIONS = [
        'theme.view', 'theme.manage', 'documentation.view', 'support.view', 'support.create',
        'shipments.view_own', 'shipments.manage_status',
        'workforce.leave_request', 'workforce.timesheet_submit', 'workforce_referral.refer',
    ];
}
