<?php

namespace App\Modules\Workforce\Security;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use Illuminate\Http\Request;

/**
 * ADR-634 (Workforce 2.0 / W-D) — contrôles d'accès RBAC fins pour Workforce.
 *
 * Centralise : (1) le droit de voir le salaire/compensation ; (2) le scope manager/self sur les
 * données d'un collaborateur (congés, pointages). Les décisions sont prises côté serveur, jamais
 * seulement masquées en Vue. `owner` conserve son bypass (via hasCompanyPermission).
 */
class WorkforceAccess
{
    /**
     * ADR-767 — PÉRIMÈTRE « collaborateurs » d'un acteur, hors requête HTTP (read-models Core) :
     * null = vue Company (profil RH : `workforce.view` + `workforce.manage` ou `workforce.view_all`, ou owner) ; sinon la
     * liste des ids visibles = soi + rapports directs (vide si l'acteur n'a pas de fiche). Même règle
     * que `hasViewAll('employee')` / `visibleEmployeeIds()` — une seule autorité, deux points d'entrée.
     *
     * @return list<int>|null
     */
    public static function employeeScopeFor(Company $company, User $actor): ?array
    {
        if (static::viewAllWith(fn (string $p) => $actor->hasCompanyPermission($company, $p), 'employee')) { // ADR-817 : règle unique
            return null;
        }

        $self = Employee::withoutCompanyScope()->where('company_id', $company->id)->where('user_id', $actor->id)->first();
        if (! $self) {
            return [];
        }

        $reports = Employee::withoutCompanyScope()->where('company_id', $company->id)->where('manager_id', $self->id)->pluck('id')->all();

        return array_values(array_unique(array_merge([$self->id], $reports)));
    }

    /** L'utilisateur peut-il MODIFIER le salaire / la compensation ? (ADR-767) */
    public static function canManageCompensation(Request $request): bool
    {
        return static::has($request, 'workforce.compensation_manage');
    }

    /** L'utilisateur peut-il voir le salaire / la compensation ? */
    public static function canReadCompensation(Request $request): bool
    {
        return static::has($request, 'workforce.compensation_read');
    }

    /** Vérif générique d'une permission company (owner bypass). Réutilisable (P2-A home). */
    public static function can(Request $request, string $permission): bool
    {
        return static::has($request, $permission);
    }

    /** Scope manager d'un domaine : null = vue globale (hasViewAll), sinon soi + rapports directs. */
    public static function scopeIdsOrNull(Request $request, string $domain): ?array
    {
        return static::hasViewAll($request, $domain) ? null : static::visibleEmployeeIds($request, $domain);
    }

    /**
     * Peut-on lire les données RH (congés/pointages) d'un collaborateur donné ?
     * Autorisé si : capacité « voir tout » du domaine, OU c'est soi-même, OU c'est un rapport direct.
     *
     * @param  string  $domain  'leave' | 'time'
     */
    public static function canViewEmployeeData(Request $request, int $employeeId, string $domain): bool
    {
        if (static::hasViewAll($request, $domain)) {
            return true;
        }

        $self = static::requesterEmployee($request);
        if (! $self) {
            return false;
        }

        if ($self->id === $employeeId) {
            return true; // soi-même
        }

        // Rapport direct : l'employé ciblé a pour manager l'employé de l'utilisateur.
        return Employee::withoutCompanyScope()
            ->where('company_id', $self->company_id)
            ->where('id', $employeeId)
            ->where('manager_id', $self->id)
            ->exists();
    }

    /**
     * B3-checkpoint (ADR-699) — PÉRIMÈTRE d'APPROBATION/REFUS d'une feuille de temps.
     * Distingue le DROIT d'action (vérifié aussi en amont par le middleware) et le PÉRIMÈTRE de données :
     *  - `timesheet_approve` → Company (tout collaborateur, y compris soi — comportement existant préservé) ;
     *  - `timesheet_approve_team` (sans Company) → RAPPORTS DIRECTS UNIQUEMENT, JAMAIS soi-même
     *    (pas d'auto-approbation via la seule permission d'équipe).
     *  - aucune des deux → refusé. Owner bypass (via has()). Réutilise manager_id (1 niveau), pas d'ABAC.
     */
    public static function canQualifyPresence(Request $request, int $employeeId): bool
    {
        // C3.1 (ADR-907) — QUALIFY the missing time / decide a presence incident of a person, never one's own :
        //  - `time_manage` → company ;
        //  - `presence_qualify` → the requester's TIME perimeter (company with a company-wide time right, else his
        //    direct reports) — a validator can settle what blocks his validation without `time_manage` ;
        //  - `timesheet_approve_team` → direct reports (existing).
        $self = static::requesterEmployee($request);
        if ($self && $self->id === $employeeId) {
            return false;
        }
        if (static::has($request, 'workforce.time_manage')) {
            return true;
        }
        if (static::has($request, 'workforce.presence_qualify') && static::canViewEmployeeData($request, $employeeId, 'time')) {
            return true;
        }
        if (static::has($request, 'workforce.timesheet_approve_team') && $self) {
            return Employee::withoutCompanyScope()->where('company_id', $self->company_id)->where('id', $employeeId)->where('manager_id', $self->id)->exists();
        }

        return false;
    }

    public static function canApproveTimesheet(Request $request, int $employeeId): bool
    {
        // Périmètre Company : permission d'approbation Company explicite (ou owner).
        if (static::has($request, 'workforce.timesheet_approve')) {
            return true;
        }

        // Périmètre équipe : rapports directs seulement, et PAS soi-même.
        if (static::has($request, 'workforce.timesheet_approve_team')) {
            $self = static::requesterEmployee($request);
            if (! $self || $self->id === $employeeId) {
                return false;
            }

            return Employee::withoutCompanyScope()
                ->where('company_id', $self->company_id)
                ->where('id', $employeeId)
                ->where('manager_id', $self->id)
                ->exists();
        }

        return false;
    }

    /** Capacité « voir tout » pour un domaine donné (réutilise les permissions existantes). */
    public static function hasViewAll(Request $request, string $domain): bool
    {
        return static::viewAllWith(fn (string $permission) => static::has($request, $permission), $domain);
    }

    /**
     * ADR-816 — THE single « see everyone » rule of each domain, independent of the HTTP request so the
     * dashboard catalogue (permission list) and the controllers apply exactly the same authority.
     *
     * @param  callable(string): bool  $has
     */
    /**
     * MF-5 — the permissions that open a company-wide perimeter in viewAllWith() (the single rule above) : granting one
     * individually widens what the person sees beyond themselves and their direct reports — the access sheet says so.
     *
     * @return list<string>
     */
    public static function companyWidePermissions(): array
    {
        return ['workforce.leave_view_all', 'workforce.timesheet_approve', 'workforce.time_manage', 'workforce.manage', 'workforce.view_all', 'workforce.planning_publish'];
    }

    public static function viewAllWith(callable $has, string $domain): bool
    {
        return match ($domain) {
            // ADR-910 R2 (GA-05) — approving is an ACTION, never a perimeter : only « see all absences » opens the company
            'leave' => $has('workforce.leave_view_all'),
            'time' => $has('workforce.timesheet_approve') || $has('workforce.time_manage'),
            // 'employee' = capacité RH de voir tous les collaborateurs (et leurs documents individuels).
            // ADR-817 (D4) : CONSULTER tout le monde = `workforce.view` + (`workforce.manage` OU `workforce.view_all`).
            // `view_all` ne donne aucune modification : les écritures restent gardées par leurs propres permissions.
            'employee' => $has('workforce.view') && ($has('workforce.manage') || $has('workforce.view_all')),
            // ADR-816 : planning global = RH qui gère (view+manage) ou publication. Volontairement SANS view_all :
            // ce périmètre borne aussi les ÉCRITURES du planning (ShiftController::planningScope).
            'planning' => ($has('workforce.view') && $has('workforce.manage')) || $has('workforce.planning_publish'),
            default => false,
        };
    }

    /** ADR-966.12 — the « see everyone » rule of a domain, for a Data Extract dataset (the archive covers the whole company) */
    public static function perimeter(string $domain): \Closure
    {
        return fn (callable $has) => static::viewAllWith($has, $domain);
    }

    /** ADR-910 R2 — publishing / replacing / deciding swaps : company-wide or team variant (the perimeter bounds it). */
    public static function canPublishPlanning(Request $request): bool
    {
        return static::has($request, 'workforce.planning_publish') || static::has($request, 'workforce.planning_publish_team');
    }

    /** Les ids des collaborateurs visibles par l'utilisateur dans un domaine (soi + rapports directs). */
    /**
     * ADR-786 — restreint une collection (modèles ou tableaux portant `employee_id`) au périmètre du
     * domaine : tout si « voir tout », sinon soi + rapports directs. Même règle que le cockpit.
     */
    public static function scopeRows(Request $request, string $domain, $rows)
    {
        if (static::hasViewAll($request, $domain)) {
            return $rows;
        }
        $ids = array_map('intval', static::visibleEmployeeIds($request, $domain));

        return collect($rows)->filter(fn ($r) => in_array((int) data_get($r, 'employee_id'), $ids, true))->values();
    }

    public static function visibleEmployeeIds(Request $request, string $domain): array
    {
        $self = static::requesterEmployee($request);
        if (! $self) {
            return [];
        }
        $ids = [$self->id];
        $reports = Employee::withoutCompanyScope()
            ->where('company_id', $self->company_id)
            ->where('manager_id', $self->id)
            ->pluck('id')->all();

        return array_values(array_unique(array_merge($ids, $reports)));
    }

    /** L'enregistrement Employee de l'utilisateur courant dans la Company, s'il existe. */
    public static function requesterEmployee(Request $request): ?Employee
    {
        $companyId = $request->attributes->get('company_id');
        $userId = $request->user()?->id;
        if (! $companyId || ! $userId) {
            return null;
        }

        return Employee::withoutCompanyScope()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->first();
    }

    private static function has(Request $request, string $permission): bool
    {
        $company = $request->attributes->get('company');
        $user = $request->user();
        if (! $company instanceof Company || ! $user) {
            return false;
        }

        return $user->hasCompanyPermission($company, $permission);
    }
}
