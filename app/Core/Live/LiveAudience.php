<?php

namespace App\Core\Live;

use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;

/**
 * ADR-868 — who may learn about an event, decided SERVER-SIDE from real rights (never from the client).
 * The same rule drives the realtime channels AND the resync endpoint, so both paths deliver the same events.
 * Scoped audiences (a data perimeter such as "managers of this employee") are resolved by the owning module.
 */
final class LiveAudience
{
    /** @var array<string, callable(Company, string|int, ?string, bool, array): int[]> */
    private static array $scopes = [];

    /** @var array<string, int[]> per-request cache of resolved scopes */
    private array $cache = [];

    /**
     * ADR-884 — permissions that have their own broadcast channel (`company.{id}.p.{perm}`). A client subscribes only to
     * these (one auth request each) instead of one channel per permission it holds (~60 for an owner). An unscoped
     * permission audience that is NOT listed here is delivered on the user channels of its holders (never lost).
     *
     * MF-5 — none any more : a channel is authorised ONCE, at subscription, so a member who later lost the permission
     * (role change, individual restriction, expiry, suspension) would keep receiving it unless HIS client let go. A
     * permission audience is now resolved from real rights at EVERY event and delivered on its holders' user channels :
     * revocation never depends on the client's cooperation.
     *
     * @var list<string>
     */
    public const BROADCAST_PERMISSIONS = [];

    public static function registerScope(string $scope, callable $resolver): void
    {
        self::$scopes[$scope] = $resolver;
    }

    /** Realtime channels the event is broadcast on (private channels, authorised in routes/channels.php). */
    public function channels(DomainEvent $e): array
    {
        $a = $e->audience ?? [];
        $cid = $e->company_id;
        if (! empty($a['all'])) {
            return ["company.{$cid}"];
        }
        if (isset($a['permission']) && ! isset($a['scope']) && in_array($a['permission'], self::BROADCAST_PERMISSIONS, true)) {
            return ["company.{$cid}.p.".self::permChannel($a['permission'])];
        }

        return array_map(fn ($u) => "user.{$u}", $this->users($e));
    }

    /** @return int[] */
    public function users(DomainEvent $e): array
    {
        $a = $e->audience ?? [];
        if (isset($a['users'])) {
            return $this->currentMembers((int) $e->company_id, array_map('intval', (array) $a['users']));
        }
        if (isset($a['permission']) && ! isset($a['scope'])) {
            $company = Company::query()->where('id', $e->company_id)->firstOrFail();

            return $this->cache[$e->company_id.':p:'.$a['permission']] ??= Membership::where('company_id', $company->id)->whereNull('suspended_at')->with('user')->get()
                ->filter(fn ($m) => $m->user instanceof User && $m->user->hasCompanyPermission($company, $a['permission']))
                ->map(fn ($m) => (int) $m->user_id)->values()->all();
        }
        if (isset($a['scope'], self::$scopes[$a['scope']])) {
            $key = $e->company_id.':'.json_encode($a);

            return $this->cache[$key] ??= $this->currentMembers((int) $e->company_id, array_map('intval',
                (self::$scopes[$a['scope']])(Company::query()->where('id', $e->company_id)->firstOrFail(), $a['id'] ?? null, $a['permission'] ?? null, (bool) ($a['self'] ?? false), $a)));
        }

        return [];
    }

    /**
     * DOC-SIGN-01 round 2 (security) — an explicit or module-resolved audience (signers, initiator, « the employee
     * themself »…) reaches only CURRENT, non-suspended members of the event's company : the user.{id} broadcast channel
     * does not know the company, so a former member must be dropped here, for every event.
     *
     * @param  int[]  $ids
     * @return int[]
     */
    private function currentMembers(int $companyId, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $members = Membership::where('company_id', $companyId)->whereNull('suspended_at')->whereIn('user_id', $ids)->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_intersect($ids, $members));
    }

    public function canSee(User $user, Company $company, DomainEvent $e): bool
    {
        if ((int) $e->company_id !== (int) $company->id) {
            return false;
        }
        $member = Membership::where('company_id', $company->id)->where('user_id', $user->id)->whereNull('suspended_at')->exists();
        if (! $member) {
            return false;
        }
        $a = $e->audience ?? [];
        if (! empty($a['all'])) {
            return true;
        }
        if (isset($a['permission']) && ! isset($a['scope'])) {
            return $user->hasCompanyPermission($company, $a['permission']);
        }

        return in_array((int) $user->id, $this->users($e), true);
    }

    public static function permChannel(string $permission): string
    {
        return str_replace(['.', ':'], '_', $permission);
    }
}
