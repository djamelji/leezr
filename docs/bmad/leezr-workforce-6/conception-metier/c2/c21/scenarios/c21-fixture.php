<?php
// C2.1 — RECIPE FIXTURE (marked clone only). Two FICTITIOUS conventions (« FICTIF — test du moteur ») ; the company
// confirms TST1 ; provisions targeting different populations, all left « to review » (no legal review simulated).
// The normalized categories are published in the browser by the Platform (not here) ; contracts are created in the
// browser by the company.
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;

$co = 1;
$tst1 = ConventionCollective::query()->firstOrCreate(['idcc' => 'TST1', 'market_key' => 'FR'], ['full_name' => 'FICTIF — convention de test du moteur (transport)', 'short_name' => 'FICTIF Transport', 'is_active' => true]);
$tst2 = ConventionCollective::query()->firstOrCreate(['idcc' => 'TST2', 'market_key' => 'FR'], ['full_name' => 'FICTIF — convention de test (entreposage)', 'short_name' => 'FICTIF Entreposage', 'is_active' => true]);
Company::query()->whereKey($co)->update(['default_convention_collective_id' => $tst1->id, 'convention_confirmed_at' => now()]);
$rule = function (string $key, $value, ?array $pop, string $domain = 'workforce', string $type = 'working_time', ?string $annex = null) use ($tst1) {
    ConventionCollectiveRule::query()->updateOrCreate(
        ['convention_collective_id' => $tst1->id, 'domain' => $domain, 'rule_type' => $type, 'rule_key' => $key, 'population_key' => ConventionCollectiveRule::populationKey($pop), 'effective_from' => '2026-01-01'],
        ['value' => is_array($value) ? $value : ['amount' => $value], 'population' => $pop, 'annex' => $annex, 'override_mode' => 'replace',
            'source' => 'FICTIF', 'reference' => 'FICTIF — test du moteur', 'review_status' => 'to_review']);
};
$rule('break_min_minutes', 30, ['categories' => ['cadre']]);
$rule('break_min_minutes', 45, ['categories' => ['personnel_roulant']]);            // same provision, same date, other population
$rule('break_target_minutes', 20, null);                                            // general
$rule('break_target_minutes', 40, ['categories' => ['cadre']]);                     // more specific
$rule('break_max_minutes', 50, ['categories' => ['cadre']]);
$rule('break_max_minutes', 60, ['work_models' => ['forfait_jours']]);               // equal specificity : conflict for a cadre au forfait
$rule('daily_hours_max', 10, ['categories' => ['personnel_roulant'], 'work_models' => ['horaire']], annex: 'Annexe 1 — personnel roulant (FICTIF)');
$rule('break_paid', true, ['time_bases' => ['part_time']]);
$rule('prevoyance_fictive', ['employer_rate_bps' => 150, 'employee_rate_bps' => 0, 'base' => 'gross'], ['categories' => ['cadre']], 'workforce_payroll', 'contribution');
echo json_encode(['tst1' => $tst1->id, 'tst2' => $tst2->id, 'rules' => ConventionCollectiveRule::query()->where('convention_collective_id', $tst1->id)->count()]), "\n";
