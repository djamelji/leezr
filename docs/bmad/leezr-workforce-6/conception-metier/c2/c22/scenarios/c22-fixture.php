<?php
// C2.2 — RECIPE FIXTURE (marked clone leezr_audit_c21 only). FICTITIOUS data ; no legal review simulated.
//  - the « Dépôt Réunion » establishment works in Indian/Reunion (two zones in one company) ;
//  - a FICTITIOUS provision of the transport convention for the « personnel roulant » population (daily rest 12 h),
//    left « to review » : it must be shown as not applied, and only to that population ;
//  - drafts written as they stand (an import, or created before a rule was tightened) : the publication must decide.
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Shift;

$co = 1;
\Illuminate\Support\Facades\DB::table('workforce_establishments')->where('company_id', $co)->where('name', 'Dépôt Réunion')->update(['timezone' => 'Indian/Reunion']);
$tst1 = ConventionCollective::query()->where('idcc', 'TST1')->firstOrFail();
ConventionCollectiveRule::query()->updateOrCreate(
    ['convention_collective_id' => $tst1->id, 'domain' => 'workforce', 'rule_type' => 'working_time', 'rule_key' => 'daily_rest_min_hours', 'population_key' => ConventionCollectiveRule::populationKey(['categories' => ['personnel_roulant']]), 'effective_from' => '2026-01-01'],
    ['value' => ['amount' => 12], 'population' => ['categories' => ['personnel_roulant']], 'annex' => 'Annexe 1 — personnel roulant (FICTIF)', 'override_mode' => 'replace',
        'source' => 'FICTIF', 'reference' => 'FICTIF — test du moteur', 'review_status' => 'to_review']);
$raw = function (int $emp, string $date, string $from, string $to, string $tz, ?string $endDate = null) use ($co) {
    return Shift::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'employee_id' => $emp, 'date' => $date, 'start_at' => "$date $from:00"],
        ['end_at' => ($endDate ?? $date)." $to:00", 'timezone' => $tz, 'status' => Shift::STATUS_DRAFT, 'notes' => 'C2.2 import (FICTIF)'])->id;
};
$out = [
    'rest_rh' => [$raw(1219, '2027-01-26', '14:00', '22:00', 'Europe/Paris'), $raw(1219, '2027-01-27', '07:00', '12:00', 'Europe/Paris')],
    'zones_depot' => [$raw(14, '2027-02-16', '18:00', '22:00', 'Indian/Reunion'), $raw(14, '2027-02-17', '05:30', '12:00', 'Europe/Paris')],
    'dst_livreur' => [$raw(1218, '2027-03-27', '14:00', '20:00', 'Europe/Paris'), $raw(1218, '2027-03-28', '07:30', '12:00', 'Europe/Paris')],
];
echo json_encode($out), "\n";
