<?php

namespace App\Modules\Workforce\Employees\Services;

use App\Company\RBAC\CompanyRole;
use App\Company\RBAC\MembershipSecurityPolicy;
use App\Company\Security\MembershipInvitation;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\Employee;
use App\Company\Security\MemberQuota;
use Illuminate\Validation\ValidationException;

/**
 * W-HR-UX-3 (ADR-668) — accès à l'espace collaborateur DEPUIS la fiche RH, sans écran Members séparé.
 *
 * RÉUTILISE strictement le mécanisme d'invitation existant (User sans mot de passe → notification de
 * définition de mot de passe ; Membership avec un rôle Company). N'invente PAS un second système de comptes.
 * Lie correctement User ↔ Membership ↔ Employee (employee.user_id). Idempotent, anti-doublon, jamais de
 * privilège administratif automatique, respect tenant/RBAC/entitlements.
 *
 * États d'accès réels (pas de confusion invitation ≠ activation) :
 *   - none      : le collaborateur n'a aucun compte lié.
 *   - invited   : compte créé, mot de passe JAMAIS défini (invitation en attente).
 *   - active    : mot de passe défini (compte activé) mais AUCUNE connexion encore enregistrée.
 *   - connected : première connexion effectuée (W-HR-UX-4 §4 — last_login_at, posé par l'event Login,
 *                 jamais déduit du seul mot de passe défini).
 * (La « suspension » n'est pas un état first-class du modèle actuel → non revendiquée ; documentée comme limite.)
 */
class EmployeeAccessService
{
    /** État d'accès courant du collaborateur + options (rôles non-admin proposables). */
    public function status(Company $company, Employee $employee): array
    {
        $user = $employee->user_id ? User::find($employee->user_id) : null;
        $membership = $user ? Membership::where('company_id', $company->id)->where('user_id', $user->id)->first() : null;

        $state = 'none';
        if ($user && $membership) {
            if ($membership->isPendingAcceptance()) {
                // M7 LOT 2 : compte pré-existant invité, acceptation par la personne en attente.
                // M7 LOT 3 : passé l'échéance, l'invitation est expirée (plus acceptable, relançable).
                $state = MembershipInvitation::isExpired($membership) ? 'invitation_expired' : 'pending_acceptance';
            } elseif ($membership->isSuspended()) {
                // SECURITY-1 : accès suspendu (membership + données conservés).
                $state = 'suspended';
            } elseif (! $user->password_set_at) {
                $state = 'invited';
            } else {
                $state = $user->last_login_at ? 'connected' : 'active';
            }
        } elseif ($user && ! $membership) {
            // Compte lié mais sans membership dans CETTE company (rare) → à ré-associer.
            $state = 'account_without_membership';
        }

        $hasActiveAccess = $membership && ! $membership->isSuspended();
        $isSelf = $membership && $user && $membership->user_id === request()?->user()?->id;
        $protected = $membership && ($membership->isOwner() || $isSelf || $this->isLastAdmin($company, $membership));

        return [
            'state' => $state,
            'email' => $employee->email,
            'has_email' => ! empty($employee->email),
            'user_status' => $user?->status,            // 'invited' | 'active' (attribut User)
            'invited_at' => $membership?->created_at?->toIso8601String(),
            'suspended_at' => $membership?->suspended_at?->toIso8601String(),
            'suspension_reason' => $membership?->suspension_reason,
            'role' => $membership?->company_role_id,
            'suggested_role' => $membership ? null : $this->defaultAccessFor($company, $employee)?->id, // MF-5 : the job's main access
            'is_admin' => (bool) $membership?->isAdmin(),
            'is_owner' => (bool) $membership?->isOwner(),
            'assignable_roles' => CompanyRole::where('company_id', $company->id)
                ->where('is_administrative', false)     // jamais de privilège admin par défaut
                ->get(['id', 'name', 'key'])->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->all(),
            'can_resend' => in_array($state, ['invited', 'pending_acceptance', 'invitation_expired'], true),
            // M7 LOT 3 : état RÉEL de l'envoi (queued | sent | failed) et échéance — null si l'accès est actif.
            'invitation' => MembershipInvitation::summary($membership),
            // Actions autorisées (sécurité admin : owner/soi/dernier admin protégés).
            'can_suspend' => $hasActiveAccess && ! $protected,
            'can_restore' => (bool) ($membership && $membership->isSuspended() && ! $membership->isPendingAcceptance()),
            'can_revoke' => $membership && ! $protected,
        ];
    }

    /** Suspend l'accès : bloque TOUT accès company côté serveur, sans rien supprimer. */
    public function suspend(Company $company, Employee $employee, int $actorId, ?string $reason = null): array
    {
        $membership = $this->membershipOrFail($company, $employee);
        $this->assertModifiable($company, $membership, $actorId, 'suspend');

        if (! $membership->isSuspended()) {
            $membership->forceFill([
                'suspended_at' => now(),
                'suspended_by' => $actorId,
                'suspension_reason' => $reason,
            ])->save();

            $this->audit($company, $employee, $actorId, \App\Core\Audit\AuditAction::MEMBER_SUSPENDED, [
                'action' => 'suspend_access', 'user_id' => $membership->user_id, 'reason' => $reason,
            ], 'warning');
        }

        return $this->status($company, $employee->refresh());
    }

    /** Rétablit l'accès suspendu. */
    public function restore(Company $company, Employee $employee, int $actorId): array
    {
        $membership = $this->membershipOrFail($company, $employee);
        // M7 LOT 2 : une invitation non acceptée ne s'active jamais par une « réactivation » admin.
        MembershipInvitation::assertAccepted($membership);

        if ($membership->isSuspended()) {
            $membership->forceFill(['suspended_at' => null, 'suspended_by' => null, 'suspension_reason' => null])->save();
            $this->audit($company, $employee, $actorId, \App\Core\Audit\AuditAction::MEMBER_REACTIVATED, [
                'action' => 'restore_access', 'user_id' => $membership->user_id,
            ]);
        }

        return $this->status($company, $employee->refresh());
    }

    /**
     * Révoque les droits Company : retire le membership (accès) et délie le compte du collaborateur.
     * NE SUPPRIME PAS l'Employee, le User, les contrats, documents, pointages, congés, logs (intégrité RH).
     * Le User persiste (autres companies / audit) et l'Employee reste ré-invitable (réembauche propre).
     */
    public function revoke(Company $company, Employee $employee, int $actorId, ?string $reason = null): array
    {
        $membership = $this->membershipOrFail($company, $employee);
        $this->assertModifiable($company, $membership, $actorId, 'revoke');

        $userId = $membership->user_id;
        $membership->delete(); // retire l'accès company uniquement (tenant-scopé)

        // Délie l'Employee du compte (les DONNÉES RH restent intactes).
        if ($employee->user_id === $userId) {
            $employee->user_id = null;
            $employee->save();
        }

        $this->audit($company, $employee, $actorId, \App\Core\Audit\AuditAction::MEMBER_ACCESS_REVOKED, [
            'action' => 'revoke_access', 'user_id' => $userId, 'reason' => $reason,
        ], 'warning');

        return $this->status($company, $employee->refresh());
    }

    private function membershipOrFail(Company $company, Employee $employee): Membership
    {
        $membership = $employee->user_id
            ? Membership::where('company_id', $company->id)->where('user_id', $employee->user_id)->first()
            : null;
        if (! $membership) {
            throw ValidationException::withMessages(['access' => 'Ce collaborateur n\'a pas d\'accès à gérer.']);
        }

        return $membership;
    }

    /** Sécurité admin : jamais l'owner, jamais soi-même, jamais le dernier administrateur. */
    private function assertModifiable(Company $company, Membership $membership, int $actorId, string $op): void
    {
        if ($membership->isOwner()) {
            throw ValidationException::withMessages(['access' => "L'accès du propriétaire de l'entreprise ne peut pas être {$this->opLabel($op)}."]);
        }
        if ($membership->user_id === $actorId) {
            throw ValidationException::withMessages(['access' => 'Vous ne pouvez pas modifier votre propre accès.']);
        }
        if ($this->isLastAdmin($company, $membership)) {
            throw ValidationException::withMessages(['access' => "Impossible : ce serait le dernier administrateur de l'entreprise."]);
        }
    }

    private function opLabel(string $op): string
    {
        return $op === 'revoke' ? 'révoqué' : 'suspendu';
    }

    /** Dernier administrateur actif — délègue à l'autorité serveur unique (ADR-752, pas de duplication). */
    private function isLastAdmin(Company $company, Membership $membership): bool
    {
        return MembershipSecurityPolicy::isLastActiveAdmin($company, $membership);
    }

    private function audit(Company $company, Employee $employee, int $actorId, string $action, array $metadata, string $severity = 'info'): void
    {
        app(\App\Core\Audit\AuditLogger::class)->logCompany(
            $company->id, $action, 'employee_access', (string) $employee->id,
            ['actorId' => $actorId, 'actorType' => 'user', 'severity' => $severity, 'metadata' => $metadata],
        );
    }

    /**
     * Donne/associe l'accès à l'espace collaborateur. Idempotent : si déjà lié, ne recrée rien.
     *
     * @throws ValidationException
     */
    public function grant(Company $company, Employee $employee, string $email, ?int $companyRoleId, int $actorId): array
    {
        $email = trim(mb_strtolower($email));
        if ($email === '') {
            throw ValidationException::withMessages(['email' => 'Une adresse e-mail est requise pour donner accès.']);
        }

        // Déjà lié + membership → rien à faire (idempotent).
        if ($employee->user_id) {
            $existing = Membership::where('company_id', $company->id)->where('user_id', $employee->user_id)->first();
            if ($existing) {
                return $this->status($company, $employee->refresh());
            }
        }

        // Rôle : défaut = 1er rôle NON-admin (jamais de privilège admin par défaut). Une attribution
        // EXPLICITE est validée par l'autorité serveur UNIQUE (ADR-752) — identique au chemin Members :
        // un rôle admin n'est attribuable que par un acteur administratif (owner/admin), jamais par
        // uniformisation aveugle.
        $role = $companyRoleId
            ? CompanyRole::where('company_id', $company->id)->where('id', $companyRoleId)->first()
            : $this->defaultAccessFor($company, $employee);
        if (! $role) {
            throw ValidationException::withMessages(['role' => $companyRoleId
                ? 'Rôle introuvable dans cette entreprise.'
                : 'Choisissez le rôle dans Leezr : aucun rôle d\'accès de base n\'est défini pour cette entreprise.']);
        }
        MembershipSecurityPolicy::assertCanAssignRole($company, $role, User::find($actorId), null);

        $user = User::where('email', $email)->first();
        $isNewUser = false;

        if (! $user) {
            // Limite de membres (entitlements) — seulement si un NOUVEAU membre est ajouté.
            $this->assertMemberLimit($company);
            $user = User::create([
                'first_name' => $employee->first_name ?: explode('@', $email)[0],
                'last_name' => $employee->last_name ?: '',
                'email' => $email,
                'password' => null,
            ]);
            $isNewUser = true;
        }

        // Anti-doublon de liaison : un compte déjà rattaché à un AUTRE collaborateur de cette company ne doit
        // pas être ré-attribué silencieusement.
        $otherEmployee = Employee::withoutGlobalScopes()->where('company_id', $company->id)
            ->where('user_id', $user->id)->where('id', '!=', $employee->id)->first();
        if ($otherEmployee) {
            throw ValidationException::withMessages(['email' => 'Ce compte est déjà rattaché à un autre collaborateur.']);
        }

        $membership = Membership::where('company_id', $company->id)->where('user_id', $user->id)->first();
        if (! $membership) {
            if (! $isNewUser) {
                $this->assertMemberLimit($company);
            }
            $membership = $company->memberships()->create([
                'user_id' => $user->id,
                'role' => 'user',
                'company_role_id' => $role->id,
            ]);
            // M7 LOT 2 : compte PRÉ-EXISTANT → accès en attente de SON acceptation (jamais silencieux).
            if (! $isNewUser) {
                MembershipInvitation::requireAcceptance($company, $membership, User::find($actorId));
            }
        }

        // Lie le collaborateur au compte.
        $employee->user_id = $user->id;
        $employee->save();

        // M7 LOT 3 : l'e-mail (invitation à accepter, ou définition du mot de passe d'un nouveau compte)
        // part par la file et son issue est enregistrée — une panne SMTP n'est plus une 500.
        if (MembershipInvitation::kind($membership) !== null) {
            MembershipInvitation::deliver($company, $membership, User::find($actorId));
        }

        app(\App\Core\Audit\AuditLogger::class)->logCompany(
            $company->id, \App\Core\Audit\AuditAction::MEMBER_ADDED,
            'employee_access', (string) $employee->id,
            ['actorId' => $actorId, 'actorType' => 'user', 'metadata' => ['action' => 'grant_portal_access', 'user_id' => $user->id, 'role_id' => $role->id]],
        );

        return $this->status($company, $employee->refresh());
    }

    /**
     * Relance l'invitation : compte pré-existant en attente (nouvelle échéance, jamais un lien de mot de
     * passe) ou compte invité sans mot de passe. L'autorité `MembershipInvitation` enregistre l'issue RÉELLE
     * de l'envoi (M7 LOT 3) — exposée dans `status().invitation`.
     */
    /**
     * MF-5 — the default access of a new account : the main access of the person's job (never an administrative one
     * without an explicit choice), else the company's basic access (ADR-962.67).
     */
    public function defaultAccessFor(Company $company, Employee $employee): ?CompanyRole
    {
        $main = \App\Modules\Workforce\Roles\CompanyRoleSpace::mainAccessOf($company, $employee->job_role_id);

        return $main && ! $main->is_administrative ? $main : CompanyRole::defaultAccess($company->id);
    }

    public function resendInvitation(Company $company, Employee $employee): array
    {
        $membership = $employee->user_id
            ? Membership::where('company_id', $company->id)->where('user_id', $employee->user_id)->with('user')->get()->first()
            : null;
        if (! $membership || MembershipInvitation::kind($membership) === null) {
            throw ValidationException::withMessages(['access' => 'Aucune invitation en attente pour ce collaborateur.']);
        }
        MembershipInvitation::resend($company, $membership, request()?->user());

        return $this->status($company, $employee);
    }

    /** Règle de quota UNIQUE (M7 LOT 3) : voir MemberQuota. */
    private function assertMemberLimit(Company $company): void
    {
        MemberQuota::reserve($company);
    }
}
