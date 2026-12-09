<?php

namespace App\Modules\Platform\Users;

use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Http\JsonResponse;

/**
 * ADR-962.39 — no role escalation through member management (`manage_platform_users`) :
 *  - changing roles needs `manage_roles` (or super admin) ;
 *  - granting or removing `super_admin` needs a super admin ;
 *  - nobody changes their own roles, except a super admin ;
 *  - an unchanged role set is always accepted (saving a name re-sends the same roles).
 */
final class PlatformRoleAssignmentPolicy
{
    /** A 403 response when the change is refused, null when it is allowed. */
    public static function refusal(?PlatformUser $actor, ?PlatformUser $target, array $current, array $requested): ?JsonResponse
    {
        $requested = array_values(array_unique(array_map('intval', $requested)));
        $current = array_map('intval', $current);
        sort($current);
        $sorted = $requested;
        sort($sorted);
        if ($target && $current === $sorted) {
            return null;
        }

        $actorIsSuper = (bool) $actor?->hasRole('super_admin');
        $superId = (int) PlatformRole::where('key', 'super_admin')->value('id');
        $touchesSuper = $superId && (in_array($superId, $requested, true) xor in_array($superId, $current, true));

        $message = match (true) {
            ! $actorIsSuper && ! $actor?->hasPermission('manage_roles') => __('Changing roles requires the role management permission.'),
            $touchesSuper && ! $actorIsSuper => __('Only a super administrator can grant or remove the super administrator role.'),
            $target && $actor && $target->id === $actor->id && ! $actorIsSuper => __('You cannot change your own roles.'),
            default => null,
        };

        return $message ? response()->json(['message' => $message], 403) : null;
    }

    /**
     * A super admin account is touched (email, deletion) only by a super admin : otherwise a member manager could
     * change its email then take it over through « forgot password », or delete it.
     */
    public static function protectedTargetRefusal(?PlatformUser $actor, PlatformUser $target, bool $changesSensitive): ?JsonResponse
    {
        if (! $changesSensitive || ! $target->hasRole('super_admin') || $actor?->hasRole('super_admin')) {
            return null;
        }

        return response()->json(['message' => __('Only a super administrator can change or delete a super administrator account.')], 403);
    }

    /**
     * Role editing (`manage_roles`) never raises one's own privileges : a non super admin neither changes the
     * permissions of a role they hold, nor grants a permission they do not hold, nor uses the reserved key.
     */
    public static function roleEditRefusal(?PlatformUser $actor, ?PlatformRole $role, array $validated): ?string
    {
        if ($actor?->hasRole('super_admin')) {
            return null;
        }
        if (($validated['key'] ?? null) === 'super_admin' || ($role?->key === 'super_admin' && isset($validated['key']) && $validated['key'] !== 'super_admin')) {
            return __('The super administrator role key is reserved.');
        }
        if (! array_key_exists('permissions', $validated)) {
            return null;
        }
        if ($role && $actor && $actor->roles()->where('platform_roles.id', $role->id)->exists()) {
            return __('You cannot change the permissions of a role you hold.');
        }
        $held = $actor ? $actor->roles()->with('permissions:id')->get()->flatMap->permissions->pluck('id')->map(fn ($v) => (int) $v)->all() : [];
        $before = $role ? $role->permissions()->pluck('platform_permissions.id')->map(fn ($v) => (int) $v)->all() : [];
        $added = array_diff(array_map('intval', $validated['permissions']), $before);

        return array_diff($added, $held) ? __('You cannot grant a permission you do not hold.') : null;
    }

    /**
     * Removes the super admin role (or deletes a super admin) only if another super admin remains — under a lock on
     * the super admins, so two simultaneous removals cannot both pass. Runs $apply inside the same transaction.
     */
    public static function whileKeepingOneSuperAdmin(PlatformUser $target, bool $removesSuper, callable $apply): ?JsonResponse
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($target, $removesSuper, $apply) {
            if ($removesSuper) {
                $superId = (int) PlatformRole::where('key', 'super_admin')->value('id');
                $others = \Illuminate\Support\Facades\DB::table('platform_role_user')->where('platform_role_id', $superId)
                    ->lockForUpdate()->pluck('platform_user_id')->reject(fn ($id) => (int) $id === $target->id)->count();
                if ($others < 1) {
                    return response()->json(['message' => __('This is the last super administrator.')], 409);
                }
            }
            $apply();

            return null;
        });
    }

    /** Role keys, for the audit trail. */
    public static function roleKeys(PlatformUser $user): array
    {
        return $user->roles()->pluck('key')->sort()->values()->all();
    }
}
