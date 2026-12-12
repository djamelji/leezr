<?php

namespace App\Console\Commands;

use App\Core\Modules\CompanyModule;
use App\Modules\Workforce\UseCases\AccrueLeaveUseCase;
use Illuminate\Console\Command;

/**
 * W-HR-UX-5 (P3) — acquisition mensuelle des congés, pour toutes les companies dont le module
 * `workforce_leave` est actif. Rejouable sans double crédit : l'idempotency_key mensuel
 * `accrual:{emp}:{type}:{YYYY-MM}` protège chaque (salarié, type, mois). Planifié le 1er du mois.
 *
 * Ne crédite QUE les types dont une règle d'accrual mensuel est configurée (accrual_mode=monthly,
 * entitlement>0) et uniquement les salariés actifs avec contrat actif — aucun droit inventé.
 */
class AccrueLeaveCommand extends Command
{
    protected $signature = 'leave:accrue {--period= : YYYY-MM (défaut = dernier mois écoulé ; jamais le mois courant ni un mois futur)} {--company= : limiter à une company}';

    protected $description = 'Acquisition mensuelle des congés pour les companies avec module workforce_leave (idempotent)';

    public function handle(AccrueLeaveUseCase $useCase): int
    {
        // ADR-910 R5 (GA-18) — the month just OVER (run on the 1st) : a running or future month is never credited
        $period = $this->option('period') ?: now()->subMonthNoOverflow()->format('Y-m');

        $query = CompanyModule::query()
            ->where('module_key', 'workforce_leave')
            ->where('is_enabled_for_company', true);

        if ($companyId = $this->option('company')) {
            $query->where('company_id', (int) $companyId);
        }

        // Cadrage F P0 : the activation reasons decide (ModuleGate), never the company_modules cache alone
        $companyIds = collect(\App\Core\Modules\ModuleAutomationGuard::filterCompanyIds('workforce_leave', $query->pluck('company_id')->unique()->values()));

        $total = 0;
        $failed = 0;
        foreach ($companyIds as $cid) {
            // ADR-965.1 / 965.3 — months missing (the leave module was off) are never credited automatically nor treated as a
            // loss of rights : they are noted « to regularise » (HR decides : credit or acknowledge) and HR is told once ;
            // the current month is then accrued as usual — a missing past month never blocks the current rights
            if ($period < now()->format('Y-m') && ($from = AccrueLeaveUseCase::gapBefore((int) $cid, $period)) !== null) {
                \App\Modules\Workforce\Leave\LeaveAccrualRegularisationService::notePending((int) $cid, $from, $period);
                $this->tellHrToRegularise((int) $cid, $from);
                $this->warn("company #{$cid}: mois {$from} → ".\Carbon\Carbon::parse($period.'-01')->subMonthNoOverflow()->format('Y-m').' à régulariser (rien de crédité pour eux)');
            }
            try {
                $processed = $useCase->execute((int) $cid, $period);
                $total += $processed;
                $this->line("company #{$cid}: {$processed} salarié(s) crédité(s) pour {$period}");
            } catch (\Throwable $e) {
                $failed++;
                $e instanceof \DomainException ? null : report($e);
                $this->error("company #{$cid}: {$e->getMessage()}");
            }
        }

        $this->info("Accrual {$period} terminé : {$companyIds->count()} company(ies), {$total} salarié(s) traité(s).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function tellHrToRegularise(int $companyId, string $from): void
    {
        $company = \App\Core\Models\Company::query()->find($companyId);
        $key = "leave-accrual-gap:{$companyId}:{$from}";
        if (! $company || \App\Core\Notifications\NotificationEvent::where('topic_key', 'workforce.leave_accrual_to_regularise')->where('entity_key', $key)->exists()) {
            return;
        }
        $hr = $company->memberships()->with('user')->get()->pluck('user')->filter()
            ->filter(fn ($u) => $u->hasCompanyPermission($company, 'workforce.leave_manage'))->values();
        \App\Core\Notifications\NotificationDispatcher::send('workforce.leave_accrual_to_regularise', $hr, ['from' => $from, 'link' => '/company/workforce/leave/balances'], $company, null, $key);
    }
}
