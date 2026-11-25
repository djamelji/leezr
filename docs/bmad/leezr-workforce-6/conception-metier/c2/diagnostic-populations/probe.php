<?php
// C2 — DIAGNOSTIC (marked clone only) : a French transport company with one convention for everyone and provisions that
// differ by population. The convention and its values are FICTITIOUS (« FICTIF — test du moteur »), left « to_review »
// (no legal review simulated) : the probe only shows WHICH candidate rule the engines pick for whom.
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Workforce\Contract\Amendments\DatedContract;
use App\Modules\Workforce\Contract\RegulatoryContext;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;

$co = 1;
\App\Core\Tenancy\CompanyContext::runFor($co, function () use ($co) {
    $out = [];
    $cc = ConventionCollective::query()->firstOrCreate(['idcc' => 'TST1', 'market_key' => 'FR'], ['full_name' => 'FICTIF — convention de test du moteur', 'short_name' => 'FICTIF TST1', 'is_active' => true]);
    Company::query()->whereKey($co)->update(['default_convention_collective_id' => $cc->id]); // the company's ONE convention
    $base = ['convention_collective_id' => $cc->id, 'domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => 'break_min_minutes', 'override_mode' => 'replace',
        'source' => 'FICTIF', 'reference' => 'FICTIF — test du moteur', 'review_status' => 'to_review'];
    ConventionCollectiveRule::query()->firstOrCreate($base + ['effective_from' => '2026-01-01'], ['value' => ['amount' => 11], 'population' => ['categories' => ['Cadre']]]);
    // 1. a second variant of the same provision, same date, for another population
    try {
        ConventionCollectiveRule::query()->create($base + ['effective_from' => '2026-01-01', 'value' => ['amount' => 22], 'population' => ['categories' => ['Ouvrier roulant']]]);
        $out['1. variant per population, same date'] = 'stored';
    } catch (\Throwable $e) {
        $out['1. variant per population, same date'] = 'REFUSED by the unique key ccr_unique (convention, domain, type, key, effective_from) : '.class_basename($e);
    }

    $people = [
        'Livreur' => ['horaire', 35, 'full_time', null, 'Ouvrier roulant'],
        'Responsable exploitation' => ['forfait_jours', null, null, 218, 'Cadre'],
        'Responsable RH' => ['horaire', 35, 'full_time', null, 'Cadre'],
        'Temps partiel' => ['horaire', 24, 'part_time', null, 'Employé'],
    ];
    foreach ($people as $label => [$model, $hours, $basis, $days, $cat]) {
        $e = Employee::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'first_name' => $label, 'last_name' => 'Diag C2'], ['status' => 'active', 'hire_date' => '2026-01-05', 'email' => strtolower(\Illuminate\Support\Str::slug($label)).'.diagc2@leezr.invalid']);
        if (! EmploymentContract::withoutGlobalScopes()->where('employee_id', $e->id)->exists()) {
            $c = app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: $model, startDate: '2026-01-05', weeklyHours: (float) ($hours ?? 35),
                compensationType: 'monthly', terms: ['time_basis' => $basis, 'forfait_days' => $days, 'professional_category' => $cat]);
            app(ActivateContractUseCase::class)->execute($c);
        }
        $ctx = app(RegulatoryContext::class)->at($e, '2026-11-25');
        $dated = DatedContract::at($e, '2026-11-25');
        $break = app(WorkforceRuleResolver::class)->resolveBreakRules(Company::query()->find($co), \Illuminate\Support\Carbon::parse('2026-11-25'), $dated)['min_duration_minutes'] ?? null;
        $candidate = collect($break['chain'] ?? [])->firstWhere('layer', 'convention');
        $out['2. '.$label] = [
            'regime' => [$ctx['regime']['work_model_key'], $ctx['regime']['time_basis'], $ctx['regime']['weekly_hours'], $ctx['regime']['forfait_days']],
            'category (free text)' => $ctx['classification']['category'],
            'convention' => [$ctx['convention']['idcc'], $ctx['convention']['origin']['kind'] ?? null],
            'convention candidate picked by the working-time engine' => $candidate ? ['value' => $candidate['value'], 'status' => $candidate['discarded'] ?? 'applied'] : null,
            'convention id read by the PAYROLL engine' => $dated->convention_collective_id, // PayrollCalculationEngine : contract only
        ];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
});
