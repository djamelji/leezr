<?php
// C1 — snapshot of every resolved Workforce rule (work time, breaks, organisation) for every company, company-wide and
// per current contract : value, source, mutability, status. Run with the code BEFORE C1 on a non-migrated clone, then
// with C1 after migration : the diff must only show the intended change (unvalidated convention rules discarded).
use App\Core\Workforce\Services\WorkforceRuleResolver;

$r = app(WorkforceRuleResolver::class);
$at = \Carbon\Carbon::parse('2026-11-25 12:00:00');
$out = [];
foreach (\App\Core\Models\Company::query()->orderBy('id')->get() as $c) {
    $ctx = ['company' => null] + \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('company_id', $c->id)->where('is_current', true)->orderBy('id')->get()->mapWithKeys(fn ($k) => ['contract:'.$k->id => $k])->all();
    foreach ($ctx as $label => $contract) {
        foreach (['work' => 'resolveWorkTimeRules', 'break' => 'resolveBreakRules', 'org' => 'resolveOrganizationRules'] as $fam => $m) {
            foreach ($r->{$m}($c, $at, $contract) as $key => $v) {
                $out["{$c->id}|{$label}|{$fam}.{$key}"] = json_encode([$v['value'], $v['source'], $v['mutability'], $v['status']]);
            }
        }
    }
}
ksort($out);
file_put_contents(getenv('SNAP_OUT'), json_encode($out, JSON_PRETTY_PRINT));
echo count($out)." rules\n";
