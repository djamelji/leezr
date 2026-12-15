<?php

namespace App\Core\Models;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Company\RBAC\MembershipPermissionAdjustment;
use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Membership extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'user_id',
        'company_id',
        'role',
        'company_role_id',
        'suspended_at',
        'suspended_by',
        'suspension_reason',
        'acceptance_pending_at',
        'invited_by',
        'invitation_delivery_status',
        'invitation_sent_at',
        'invitation_delivery_error',
        'invitation_expires_at',
        'invitation_expired_at',
    ];

    protected $casts = [
        'suspended_at' => 'datetime',
        'acceptance_pending_at' => 'datetime',
        'invitation_sent_at' => 'datetime',
        'invitation_expires_at' => 'datetime',
        'invitation_expired_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** PRODUCT-SECURITY-1 (ADR-688): access is suspended (membership kept, all data preserved). */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /**
     * M7 LOT 2: invitation of a PRE-EXISTING account not yet accepted by its owner. Such a
     * membership is also suspended (no access anywhere) and only the recipient can activate it.
     */
    public function isPendingAcceptance(): bool
    {
        return $this->acceptance_pending_at !== null;
    }

    public function companyRole(): BelongsTo
    {
        return $this->belongsTo(CompanyRole::class);
    }

    public function permissionAdjustments(): HasMany
    {
        return $this->hasMany(MembershipPermissionAdjustment::class);
    }

    /**
     * MF-5 — the permissions this member really holds (not the owner, who bypasses) : the role's effective ones
     * (ADR-808 : pending excluded), plus the active individual grants, minus the active individual restrictions — a
     * restriction always wins. A grant never gives an administration right to a non-administrative role, never a
     * right still pending confirmation in its module, never a permission unknown to the catalogue.
     *
     * @return list<string>
     */
    public function effectivePermissionKeys(): array
    {
        if (! $this->companyRole) {
            return [];
        }
        $keys = $this->companyRole->effectivePermissionKeys();
        $adjustments = MembershipPermissionAdjustment::withoutGlobalScopes()->where('membership_id', $this->id)->active()->get(['permission_key', 'effect']);
        if ($adjustments->isEmpty()) {
            return $keys;
        }
        $grants = $adjustments->where('effect', 'grant')->pluck('permission_key')->unique()->all();
        if ($grants) {
            $catalog = CompanyPermission::whereIn('key', $grants)->get(['key', 'is_admin']);
            $grants = $catalog->filter(fn ($p) => $this->companyRole->is_administrative || ! in_array($p->key, MembershipPermissionAdjustment::PROTECTED, true))->pluck('key')->all();
            $grants = array_diff($grants, \App\Core\Modules\Setup\PendingModuleAccess::suspendedInCompany((int) $this->company_id));
        }

        return array_values(array_diff(array_unique(array_merge($keys, $grants)),
            $adjustments->where('effect', 'restrict')->pluck('permission_key')->all()));
    }

    /** MF-5 — one permission, through the same computation (the single source of what a member may do). */
    public function holdsPermission(string $key): bool
    {
        if (! $this->companyRole) {
            return false;
        }
        if (! MembershipPermissionAdjustment::withoutGlobalScopes()->where('membership_id', $this->id)->where('permission_key', $key)->exists()) {
            return $this->companyRole->hasPermission($key); // the common case : no individual exception on this key
        }

        return in_array($key, $this->effectivePermissionKeys(), true);
    }

    public function isOwner(): bool
    {
        return $this->role === 'owner';
    }

    /**
     * Is this membership administrative?
     *
     * Owner always bypasses. For all others, CompanyRole.is_administrative
     * is the sole source of truth.
     */
    public function isAdmin(): bool
    {
        if ($this->role === 'owner') {
            return true;
        }

        return (bool) $this->companyRole?->is_administrative;
    }
}
