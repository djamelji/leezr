<?php

namespace App\Core\DataExtract;

use App\Core\Models\Company;
use App\Core\Models\User;

/**
 * P1b-7 (ADR-966.8) — the one lock on confidential and sensitive datasets. Closed by default : such a dataset is produced
 * only when ALL hold —
 *  1. the owner's exposure policy names THIS dataset (config `data_extract.exposure`, keyed by dataset : never a global
 *     switch, never set from a request) with the decision that opened it ;
 *  2. the person who receives the archive is still an active member of the company ;
 *  3. that person holds the dataset's business permission (RBAC ; the classification alone never grants anything, the
 *     permission alone never opens a locked dataset).
 * Checked when the archive is built (before each dataset, so a change during the build is seen) and again at download.
 * Conditions 2 and 3 also guard an ORDINARY dataset that requires a business permission (ADR-966.10) : losing that
 * permission withholds it too. Ordinary datasets without permission (the historical archive) are unchanged.
 */
final class ExposurePolicy
{
    public const LOCKED_SENSITIVITIES = ['confidential', 'sensitive'];

    public const LOCKED = 'locked_by_policy';

    public const DENIED = 'permission_denied';

    public const PERIMETER = 'perimeter_denied';

    /** ADR-966.16 : a dataset without a declared scope, or about one individual, never enters a company archive */
    public const UNDECLARED = 'scope_undeclared';

    public const INDIVIDUAL = 'individual_scope';

    /**
     * P2 — a dataset that declares no business permission is delivered on the export right alone : the owner's (and an
     * exceptional recipient's, approved by two operators). A member requesting through `data_extract.request` gets no such
     * dataset — the right to request grants no business data (fail closed).
     */
    public const OWNER_ONLY = 'owner_only';

    /** a dataset whose delivery depends on who receives the archive : re-checked during the build and at download */
    public static function isGuarded(DatasetDefinition $dataset): bool
    {
        return self::isLocked($dataset) || $dataset->permission !== null || $dataset->perimeter !== null || $dataset->scope !== 'company';
    }

    public static function isLocked(DatasetDefinition $dataset): bool
    {
        return in_array($dataset->sensitivity, self::LOCKED_SENSITIVITIES, true);
    }

    /** the owner's decision opening this dataset, or null */
    public static function decision(string $datasetKey): ?string
    {
        $rule = (config('data_extract.exposure') ?? [])[$datasetKey] ?? null;

        return is_array($rule) && is_string($rule['decision'] ?? null) && trim($rule['decision']) !== '' ? $rule['decision'] : null;
    }

    /**
     * null : the dataset may be produced for this holder ; otherwise why it is withheld
     *
     * @param  ?string  $origin  the extraction's origin : a member's own request (P2) withholds what no permission opens
     */
    public static function refusal(DatasetDefinition $dataset, Company $company, ?User $holder, ?string $origin = null): ?string
    {
        if ($dataset->scope === null) {
            return self::UNDECLARED;
        }
        if ($dataset->scope === 'individual') {
            return self::INDIVIDUAL;
        }
        if ($dataset->scope === 'business_perimeter' && $dataset->perimeter === null) {
            return self::UNDECLARED; // a business perimeter without the module's rule is not declared : fail closed
        }
        $locked = self::isLocked($dataset);
        if ($locked && self::decision($dataset->key) === null) {
            return self::LOCKED;
        }
        if ($origin === \App\Core\DataExport\CompanyDataExport::ORIGIN_MEMBER && $dataset->permission === null && $dataset->perimeter === null) {
            return self::OWNER_ONLY;
        }
        if (! $locked && $dataset->permission === null && $dataset->perimeter === null) {
            return null; // an ordinary dataset with no business permission : the export right itself suffices (historical content)
        }
        $membership = $holder?->membershipFor($company);
        if ($membership === null || $membership->isSuspended()) {
            return self::DENIED;
        }
        if ($dataset->permission !== null && ! self::holds($holder, $company, $dataset->permission)) {
            return self::DENIED;
        }
        if ($dataset->perimeter !== null && ! ($dataset->perimeter)(fn (string $p) => $holder->hasCompanyPermission($company, $p))) {
            return self::PERIMETER; // ADR-966.12 : the permission is held, but not on the whole company
        }

        return null;
    }

    /**
     * « a|b » : any of these business permissions (ADR-966.13 — the application's own « any of » rules, e.g. discipline) ;
     * « a&b » : ALL of them (P1c-6, ADR-980 — the application's cumulative rules, e.g. the declared DSN : export AND pay).
     * One operator per expression : a mixed « a&b|c » has no precedence here and is REFUSED, like any malformed expression
     * (empty, empty operand) — refused before any permission is read, so no role (not even the owner's, who holds every
     * permission) ever makes it hold.
     */
    public static function holds(User $holder, Company $company, string $permission): bool
    {
        $keys = self::operands($permission);
        if ($keys === null) {
            return false;
        }
        $all = str_contains($permission, '&');
        foreach ($keys as $p) {
            $held = $holder->hasCompanyPermission($company, $p);
            if ($all && ! $held) {
                return false;
            }
            if (! $all && $held) {
                return true;
            }
        }

        return $all;
    }

    /** @return ?list<string> the permission keys of a well-formed expression (« a », « a|b… » or « a&b… »), null otherwise */
    public static function operands(string $permission): ?array
    {
        $expr = preg_replace('/\s+/', '', $permission);
        if (! preg_match('/^[a-z0-9_.]+(?:([&|])[a-z0-9_.]+(?:\1[a-z0-9_.]+)*)?$/', $expr)) {
            return null;
        }

        return preg_split('/[&|]/', $expr);
    }

    /** ADR-966.13 — fingerprint of what a dataset withholds for this holder (never the ids themselves : the manifest is shown) */
    public static function selfFingerprint(DatasetDefinition $dataset, Company $company, ?int $holderId): ?string
    {
        if ($dataset->selfScope === null) {
            return null;
        }
        $ids = $holderId === null ? [] : array_map('intval', ($dataset->selfScope)($company, $holderId));
        sort($ids);

        return hash('sha256', $company->id.'|'.$dataset->key.'|'.implode(',', $ids));
    }

    /** who receives the archive : the designated recipient (exceptional export) or the requester */
    public static function holder(?int $recipientUserId, ?int $requesterUserId): ?User
    {
        $id = $recipientUserId ?? $requesterUserId;

        return $id ? User::find($id) : null;
    }
}
