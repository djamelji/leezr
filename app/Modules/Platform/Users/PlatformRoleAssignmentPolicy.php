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
}
