<?php
// C2.2.1 — RECIPE FIXTURE (marked clone leezr_audit_c221b only). FICTITIOUS data ; no legal value published, no legal
// review simulated : the extra Market limit below is a recipe value « to review » on the clone.
//  - work_days_week_max 6 (FICTIF, to review) : the worked-days check has a value to compare with ;
//  - drafts written as they stand (an import) for the shared rest, worked days, selective publication and convention.
use App\Core\Markets\MarketRuleSet;
use App\Core\Workforce\Shift;

$co = 1;
MarketRuleSet::query()->firstOrCreate(['market_key' => 'FR', 'domain' => 'workforce', 'rule_key' => 'work_days_week_max', 'scope' => 'national', 'effective_from' => '2000-01-01'],
    ['value' => ['amount' => 6, 'unit' => 'days'], 'source' => 'FICTIF', 'reference' => 'FICTIF — recette C2.2.1 (aucune valeur légale publiée)', 'review_status' => 'to_review']);
$raw = function (int $emp, string $date, string $from, string $to, ?string $endDate = null) use ($co) {
    return Shift::withoutGlobalScopes()->firstOrCreate(['company_id' => $co, 'employee_id' => $emp, 'date' => $date, 'start_at' => "$date $from:00"],
        ['end_at' => ($endDate ?? $date)." $to:00", 'timezone' => 'Europe/Paris', 'status' => Shift::STATUS_DRAFT, 'notes' => 'C2.2.1 import (FICTIF)'])->id;
};
$next = fn (string $d) => \Carbon\Carbon::parse($d)->addDay()->toDateString();
$out = ['shared_w1' => [], 'shared_w2' => [], 'shared_sunday' => null, 'days7' => [], 'night' => [], 'selective' => [], 'convention' => []];
foreach (['2027-05-03', '2027-05-04', '2027-05-05', '2027-05-06', '2027-05-07', '2027-05-08'] as $d) {
    $out['shared_w1'][] = $raw(1219, $d, '16:00', '00:00', $next($d)); // RH : evenings until midnight
}
foreach (['2027-05-11', '2027-05-12', '2027-05-13', '2027-05-14', '2027-05-15'] as $d) {
    $out['shared_w2'][] = $raw(1219, $d, '08:00', '16:00');
}
$out['shared_sunday'] = $raw(1219, '2027-05-16', '08:00', '16:00');
// temps partiel : 7 dates in the week but a 44 h rest inside it
$out['days7'][] = $raw(16, '2027-05-17', '00:00', '02:00');
$out['days7'][] = $raw(16, '2027-05-18', '22:00', '23:00');
foreach (['2027-05-19', '2027-05-20', '2027-05-21', '2027-05-22', '2027-05-23'] as $d) {
    $out['days7'][] = $raw(16, $d, '10:00', '14:00'); // 11 h after Tuesday 23:00 : only the worked days are at stake
}
foreach (['2027-05-24', '2027-05-25', '2027-05-26', '2027-05-27', '2027-05-28'] as $d) {
    $out['night'][] = $raw(16, $d, '08:00', '12:00');
}
$out['night'][] = $raw(16, '2027-05-29', '22:00', '04:00', '2027-05-30'); // Saturday night ends on Sunday
// livreur : a selection with eligible and blocked shifts (dependencies)
$out['selective'] = [
    'mon_ok' => $raw(1218, '2027-06-07', '08:00', '14:00'),
    'tue_evening' => $raw(1218, '2027-06-08', '14:00', '22:00'),
    'wed_after_9h' => $raw(1218, '2027-06-09', '07:00', '12:00'),
    'thu_13h' => $raw(1218, '2027-06-10', '06:00', '19:00'),
    'fri_ok' => $raw(1218, '2027-06-11', '08:00', '12:00'),
];
// livreur (personnel roulant) : 11 h 30 of rest — the 12 h provision of the convention is identified, not validated
$out['convention'] = [$raw(1218, '2027-06-14', '10:00', '19:30'), $raw(1218, '2027-06-15', '07:00', '12:00')];
// phase « twelve » : Monday 12 April is refused on the screen by the COVERAGE check (overstaffing, unrelated to working
// time) — written as an import so the series is the 12 consecutive days of the scenario
$out['twelve_monday'] = $raw(1218, '2027-04-12', '08:00', '14:00');
echo json_encode($out), "\n";
