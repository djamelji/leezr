<?php

namespace App\Console\Commands;

use App\Company\Security\MemberQuota;
use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\CompanyEntitlements;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceLine;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleGate;
use App\Core\Modules\PlatformModule;
use App\Core\Modules\Pricing\ModuleQuoteCalculator;
use App\Modules\Workforce\ReadModels\EmployeeReadModel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * BILL-SEAT-01 — READ-ONLY audit of paid modules, focused on `per_seat` pricing (framing : it was computed as 0 ; since
 * the implementation, ModuleQuoteCalculator::price is tri-state and a per-seat activation records a contract snapshot).
 * Historical companies using a per-seat module without any add-on row are REPORTED only (Q12 : owner decision pending).
 *
 * N'ÉCRIT RIEN : no option to apply anything, no regularisation, no deactivation, no invoice (owner decisions).
 * Defence in depth : the whole run happens inside a transaction that is ALWAYS rolled back (as BillingRun::simulate), so
 * even an incidental write by a reader could not persist.
 *
 * Per company and per paid module ACTIVE for it :
 *   - pricing model and the computed monthly amount (what Billing would bill) ;
 *   - for per_seat : the seeded/contracted parameters of the plan, the population by the canonical rule
 *     (EmploymentSituation::countsInWorkforce through EmployeeReadModel::countBySituation) and, for comparison only, the
 *     member quota (MemberQuota::used : access accounts) ; a THEORETICAL monthly amount, labelled as such — NOT an amount
 *     due : the per_seat rule is not decided, and the count is today's, not a historical one ;
 *   - the add-on subscription (missing, inactive, amount 0 / differing from the computed one) ;
 *   - the invoice lines ever written for the module, and the subscription periods since the module decision
 *     (potentially affected periods).
 */
class BillingSeatAuditCommand extends Command
{
    protected $signature = 'billing:seat-audit
        {--company= : Restrict to one company (id)}
        {--json : Full JSON output}';

    protected $description = 'BILL-SEAT-01 — read-only audit of paid modules (per_seat focus). Writes nothing.';

    public function handle(): int
    {
        DB::beginTransaction();
        try {
            $report = $this->build($this->option('company') ? (int) $this->option('company') : null);
        } finally {
            DB::rollBack(); // READ-ONLY : nothing this run touched survives
        }

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info('=== BILL-SEAT-01 — audit des modules payants (LECTURE SEULE — aucune écriture) ===');
        $this->line('Base : '.DB::connection()->getDatabaseName().' · '.$report['generated_at']);
        $this->line(sprintf('Sociétés : %d · modules payants actifs : %d · dont per_seat : %d · anomalies : %d',
            $report['companies'], count($report['rows']), count(array_filter($report['rows'], fn ($r) => $r['pricing_model'] === 'per_seat')),
            count(array_filter($report['rows'], fn ($r) => $r['findings'] !== []))));
        $this->newLine();
        $this->table(
            ['Société', 'Plan', 'Abo', 'Module', 'Modèle', 'Calculé/mois', 'Effectif', 'Accès', 'Inclus', 'PU', 'Théorique/mois', 'Addon sub', 'Lignes fact.', 'Périodes', 'Constats'],
            array_map(fn ($r) => [
                $r['company_id'].' '.mb_strimwidth((string) $r['company_name'], 0, 18, '…'),
                $r['plan_key'],
                $r['subscription'] ? $r['subscription']['status'].'/'.$r['subscription']['interval'] : '—',
                $r['module_key'],
                $r['pricing_model'],
                $r['computed_monthly_cents'],
                $r['seat']['workforce'] ?? '',
                $r['seat']['member_quota_used'] ?? '',
                $r['seat']['included'] ?? '',
                $r['seat']['unit_price'] ?? '',
                $r['seat']['theoretical_monthly_cents'] ?? '',
                $r['addon_subscription'] ? ($r['addon_subscription']['active'] ? 'active ' : 'inactive ').$r['addon_subscription']['amount_cents'] : 'absente',
                $r['invoice_lines'],
                count($r['periods_since_decision']),
                implode(', ', $r['findings']),
            ], $report['rows']),
        );
        if ($report['orphan_addon_subscriptions'] !== []) {
            $this->newLine();
            $this->line('Abonnements add-on actifs sans module actif :');
            foreach ($report['orphan_addon_subscriptions'] as $o) {
                $this->line(sprintf('  société %d · %s · %d c', $o['company_id'], $o['module_key'], $o['amount_cents']));
            }
        }
        $this->newLine();
        $this->line('« Théorique/mois » = max(0, effectif − inclus) × PU, effectif du jour : ILLUSTRATION, pas un montant dû.');

        return self::SUCCESS;
    }

    /** @return array{generated_at: string, companies: int, rows: list<array>, orphan_addon_subscriptions: list<array>} */
    private function build(?int $onlyCompany): array
    {
        $paid = PlatformModule::whereNotNull('addon_pricing')->get()->keyBy('key');
        $rows = [];
        $orphans = [];
        $companies = Company::query()->when($onlyCompany, fn ($q) => $q->whereKey($onlyCompany))->orderBy('id')->get();

        foreach ($companies as $company) {
            $plan = CompanyEntitlements::planKey($company);
            $sub = Subscription::where('company_id', $company->id)->where('is_current', 1)->first();
            $population = null;

            foreach ($paid as $key => $pm) {
                $active = ModuleGate::isActive($company, $key);
                $addon = CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $company->id)->where('module_key', $key)->first();
                $addonActive = $addon && ($addon->deactivated_at === null || $addon->deactivated_at->isFuture());
                if (! $active) {
                    if ($addonActive) {
                        $orphans[] = ['company_id' => $company->id, 'module_key' => $key, 'amount_cents' => (int) $addon->amount_cents];
                    }

                    continue;
                }
                $model = $pm->addon_pricing['pricing_model'] ?? 'flat';
                // BILL-SEAT-01 — the price Billing now computes for this company (tri-state) : null = undetermined
                $computedPrice = ModuleQuoteCalculator::price($pm, $plan, $company);
                $computed = $computedPrice->monthlyCents;
                $findings = [];

                $seat = null;
                if ($model === 'per_seat') {
                    $population ??= EmployeeReadModel::countBySituation($company->id);
                    $params = (array) ($pm->addon_pricing['pricing_params'] ?? []);
                    $included = $params['included'][$plan] ?? null;
                    $unit = $params['overage_unit_price'][$plan] ?? null;
                    $theoretical = ($included === null || $unit === null) ? null
                        : (int) round(max(0, $population['workforce'] - (int) $included) * ((float) $unit) * 100);
                    $seat = ['metric' => $pm->addon_pricing['pricing_metric'] ?? null, 'workforce' => $population['workforce'],
                        'by_situation' => array_diff_key($population, ['workforce' => 1]), 'member_quota_used' => MemberQuota::used($company),
                        'included' => $included, 'unit_price' => $unit, 'theoretical_monthly_cents' => $theoretical];
                    $findings[] = 'per_seat_price_'.$computedPrice->status; // priced | zero | undetermined (BILL-SEAT-01)
                    if (! $addon) {
                        $findings[] = 'historical_per_seat_without_contract'; // Q12 : audit only, owner decision pending
                    }
                    if ($included === null || $unit === null) {
                        $findings[] = 'per_seat_params_missing_for_plan';
                    } elseif ($theoretical > 0) {
                        $findings[] = 'theoretical_amount_above_zero';
                    }
                    if (($seat['metric'] ?? null) !== 'employees') {
                        $findings[] = 'metric_not_employees:'.($seat['metric'] ?? 'null');
                    }
                } elseif (! in_array($model, ['flat', 'plan_flat'], true)) {
                    $findings[] = 'price_undetermined';
                }

                if (! $addon) {
                    $findings[] = $computed > 0 ? 'paid_module_without_addon_subscription' : 'no_addon_subscription';
                } elseif (! $addonActive) {
                    $findings[] = 'addon_subscription_inactive_but_module_active';
                } elseif ((int) $addon->amount_cents <= 0) {
                    $findings[] = 'addon_subscription_amount_zero';
                } elseif ($model !== 'per_seat' && $computed > 0 && (int) $addon->amount_cents !== $computed) {
                    $findings[] = 'contracted_amount_differs_from_catalogue'; // may be legitimate (acquired price) : to review, never to "fix"
                }
                if (! $sub) {
                    $findings[] = 'no_current_subscription';
                }

                $lines = InvoiceLine::whereHas('invoice', fn ($q) => $q->where('company_id', $company->id))->where('module_key', $key);
                // the activation (ModuleGate step 5 : the activation reason), else the module decision, else the add-on row
                $since = \App\Core\Modules\CompanyModuleActivationReason::withoutGlobalScopes()->where('company_id', $company->id)->where('module_key', $key)->min('created_at')
                    ?? CompanyModule::withoutGlobalScopes()->where('company_id', $company->id)->where('module_key', $key)->value('created_at')
                    ?? $addon?->activated_at;
                $periods = $since === null ? [] : Invoice::where('company_id', $company->id)->whereNull('parent_invoice_id')
                    ->whereNotNull('finalized_at')->where('period_end', '>', $since)->whereNotIn('status', ['void', 'draft'])
                    ->orderBy('period_start')->get(['id', 'period_start', 'period_end', 'status'])
                    ->map(fn ($i) => ['invoice_id' => $i->id, 'start' => optional($i->period_start)->toDateString(),
                        'end' => optional($i->period_end)->toDateString(), 'status' => $i->status])->all();

                $rows[] = [
                    'company_id' => $company->id, 'company_name' => $company->name, 'company_status' => $company->status, 'plan_key' => $plan,
                    'subscription' => $sub ? ['id' => $sub->id, 'status' => $sub->status, 'interval' => $sub->interval,
                        'period_start' => optional($sub->current_period_start)->toDateString(), 'period_end' => optional($sub->current_period_end)->toDateString()] : null,
                    'module_key' => $key, 'pricing_model' => $model, 'computed_monthly_cents' => $computed,
                    'seat' => $seat,
                    'addon_subscription' => $addon ? ['active' => $addonActive, 'amount_cents' => $addon->amount_cents === null ? null : (int) $addon->amount_cents,
                        'interval' => $addon->interval, 'activated_at' => optional($addon->activated_at)->toDateString(),
                        'deactivated_at' => optional($addon->deactivated_at)->toDateString()] : null,
                    'invoice_lines' => (clone $lines)->count(), 'invoice_lines_amount_cents' => (int) (clone $lines)->sum('amount'),
                    'module_decision_at' => $since ? \Illuminate\Support\Carbon::parse($since)->toDateString() : null,
                    'periods_since_decision' => $periods,
                    'findings' => $findings,
                ];
            }
        }

        return ['generated_at' => now()->toIso8601String(), 'companies' => $companies->count(), 'rows' => $rows, 'orphan_addon_subscriptions' => $orphans];
    }
}
