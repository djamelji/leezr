<?php

namespace App\Modules\Workforce\Listeners;

use App\Core\Events\ModuleEnabled;
use Database\Seeders\LeaveTypeSeeder;

/**
 * W-HR-UX-5 (P3) — initialise les types de congés AUTORISÉS d'une company dès que le module
 * `workforce_leave` est activé (les verticales activent workforce en ADDON, pas au jobdomain :
 * le bon hook est donc l'activation du module, pas la création de la company).
 *
 * Idempotent : `LeaveTypeSeeder::seedForCompany` fait des `updateOrCreate` sur (company_id, code)
 * = contrainte unique DB `wlt_company_code_unique`. Ré-activer le module ne duplique rien.
 *
 * Les droits (accrual) ne sont PAS crédités ici : seuls les TYPES configurés par market sont posés.
 * L'acquisition se déclenche à l'embauche / périodiquement, uniquement pour les types dont une
 * règle d'accrual est configurée (voir AccrueLeaveUseCase + commandes leave:accrue / leave:consume-due).
 */
class SeedLeaveTypesOnModuleEnabled
{
    public function handle(ModuleEnabled $event): void
    {
        if ($event->moduleKey !== 'workforce_leave') {
            return;
        }

        // CU (ADR-907) — the company's Market (or the Market Platform declared as default) ; none → no leave types,
        // never the French list by default
        if ($market = \App\Core\Markets\CompanyMarket::keyOf($event->company->id)) {
            app(LeaveTypeSeeder::class)->seedForCompany($event->company->id, $market);
        }

        // ADR-818 (chantier G) — Congés activé APRÈS les contrats : les salariés déjà sous contrat actif
        // n'avaient aucun solde (« activez votre contrat » alors qu'il l'est). On ouvre leur part du mois
        // courant avec le MÊME moteur et la même clé idempotente que l'activation d'un contrat : aucune règle
        // de calcul modifiée, aucun double avec le cumul mensuel. Non bloquant : l'activation du module réussit.
        $period = now()->format('Y-m');
        $employees = \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()
            ->where('company_id', $event->company->id)->where('is_current', true)
            ->where('status', \App\Core\Workforce\EmploymentContract::STATUS_ACTIVE)->pluck('employee_id')->unique();
        foreach ($employees as $employeeId) {
            try {
                app(\App\Modules\Workforce\UseCases\AccrueLeaveUseCase::class)->executeForEmployee($event->company->id, (int) $employeeId, $period);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
