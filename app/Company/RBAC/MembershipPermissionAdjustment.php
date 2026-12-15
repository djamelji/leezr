<?php

namespace App\Company\RBAC;

use App\Core\Models\Membership;
use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * MF-5 — one individual exception to a member's role : a permission granted or restricted for that membership,
 * optionally temporary. Active = not revoked, started, not ended — checked at every permission check, so an expiry
 * or a revocation is effective immediately on the server, whatever the screen shows.
 */
class MembershipPermissionAdjustment extends Model
{
    use BelongsToCompany;

    public const EFFECTS = ['grant', 'restrict'];

    /**
     * MF-5 — the company's STRUCTURE (roles, accounts and credentials, settings, billing, modules, trade, integrations,
     * workforce and signature administration) : never granted individually to a member whose role is not
     * administrative. Every other permission — sensitive ones included — is delegable by someone who may delegate it.
     */
    public const PROTECTED = ['roles.manage', 'members.credentials', 'members.manage', 'settings.manage', 'billing.manage',
        'modules.manage', 'jobdomain.manage', 'integrations.manage', 'audit.view', 'workforce.admin', 'workforce_signature.admin'];

    protected $fillable = ['company_id', 'membership_id', 'permission_key', 'effect', 'reason', 'starts_at', 'ends_at',
        'revoked_at', 'created_by', 'revoked_by', 'expiry_notified_at'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'revoked_at' => 'datetime', 'expiry_notified_at' => 'datetime'];

    protected static function booted(): void
    {
        $forget = fn (self $a) => app(AdjustedPermissionKeys::class)->forget((int) $a->membership_id);
        static::saved($forget);
        static::deleted($forget);
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        $now = now();

        return $q->whereNull('revoked_at')
            ->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    /** Not revoked and not yet ended (active now, or starting later) : what the member's access sheet lists. */
    public function scopeCurrent(Builder $q): Builder
    {
        return $q->whereNull('revoked_at')->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }
}
