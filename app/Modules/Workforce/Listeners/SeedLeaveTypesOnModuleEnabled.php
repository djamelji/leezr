<?php

namespace App\Modules\Workforce\Listeners;

use App\Core\Events\ModuleEnabled;

/**
 * W-HR-UX-5 (P3) — initialise les types de congés AUTORISÉS d'une company dès que le module
 * `workforce_leave` est activé (les verticales activent workforce en ADDON, pas au jobdomain :
 * le bon hook est donc l'activation du module, pas la création de la company).
 *
 * Idempotent et non destructif (ADR-962.69) : `LeaveTypeSeeder::seedForCompany` ne crée que les types manquants (firstOrCreate sur (company_id, code))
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
            app(\App\Modules\Workforce\Leave\ReferenceLeaveTypeProvisioner::class)->provision($event->company->id, $market); // ADR-962.72 : validated Market catalog, else the coded list
        }

        // ADR-818 (chantier G) — Congés activé APRÈS les contrats : les salariés déjà sous contrat actif
        // n'avaient aucun solde (« activez votre contrat » alors qu'il l'est). On ouvre leur part du mois
        // courant avec le MÊME moteur et la même clé idempotente que l'activation d'un contrat : aucune règle
        // de calcul modifiée, aucun double avec le cumul mensuel. Non bloquant : l'activation du module réussit.
        // ADR-910 R5 (GA-18) — no credit of the RUNNING month (a projection, shown « being acquired » by the balances) :
        // the monthly run credits it once over, with the same idempotent key
    }
}
