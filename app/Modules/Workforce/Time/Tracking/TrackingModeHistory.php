<?php

namespace App\Modules\Workforce\Time\Tracking;

use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\EmploymentContractAmendment;
use App\Core\Workforce\TimePolicyAssignment;
use App\Modules\Workforce\Time\Policies\TimePolicyResolver;
use Carbon\CarbonImmutable;

/**
 * C2.3 (ADR-907) — the history of a person's EFFECTIVE tracking mode : every date where something that decides it changes
 * (an assignment of the person, of their contract regime, of their position or of the Company ; a contract or an
 * amendment that changes the regime) is read through the ONE resolver, and consecutive equal states are merged. Past
 * segments are reproducible ; future ones (a change at a future date) are shown before they apply. Read only.
 */
final class TrackingModeHistory
{
    /** @return list<array{from: string, to: ?string, tracking: string, counting: string, mode: string, policy: ?string, origin: string, work_model: ?string, warnings: array, conflicts: array, state: string}> */
    public static function for(Employee $employee, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $today = CarbonImmutable::today();
        // ADR-934.7 : never before the person exists for the company (a recruit created today has no history a year ago)
        $since = collect([$employee->hire_date, $employee->created_at])->filter()->map(fn ($d) => CarbonImmutable::parse($d)->startOfDay())->min();
        $from ??= $since && $since->gt($today->subYear()) ? $since : $today->subYear();
        $to ??= $today->addYear();
        $dates = collect([$from->toDateString(), $today->toDateString()]);

        $assignments = TimePolicyAssignment::withoutGlobalScopes()->where('company_id', $employee->company_id)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('scope', 'employee')->where('scope_id', $employee->id))
                ->orWhere(fn ($w) => $w->where('scope', 'job_role')->where('scope_id', $employee->job_role_id))
                ->orWhere('scope', 'company')->orWhere('scope', 'work_model'))
            ->get(['effective_from', 'effective_to']);
        foreach ($assignments as $a) {
            $dates->push($a->effective_from?->toDateString());
            $a->effective_to && $dates->push($a->effective_to->addDay()->toDateString());
        }
        $contracts = EmploymentContract::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)->get(['id', 'start_date', 'end_date']);
        foreach ($contracts as $c) {
            $dates->push($c->start_date?->toDateString());
            $c->end_date && $dates->push($c->end_date->addDay()->toDateString());
        }
        $amend = EmploymentContractAmendment::withoutGlobalScopes()->whereIn('contract_id', $contracts->pluck('id'))
            ->where('status', EmploymentContractAmendment::STATUS_EFFECTIVE)->pluck('effective_date');
        foreach ($amend as $d) {
            $dates->push(CarbonImmutable::parse($d)->toDateString());
        }

        $points = $dates->filter()->unique()->filter(fn ($d) => $d >= $from->toDateString() && $d <= $to->toDateString())->sort()->values();
        $out = [];
        foreach ($points as $d) {
            $p = TimePolicyResolver::at($employee, $d);
            $state = ['tracking' => $p['tracking'] ?? ($p['mode'] === 'B' ? 'days' : 'clock'), 'counting' => $p['counting'], 'mode' => $p['mode'], 'policy' => $p['name'],
                'origin' => $p['origin'], 'work_model' => $p['work_model'], 'warnings' => $p['warnings'], 'conflicts' => $p['conflicts']];
            $last = $out ? $out[count($out) - 1] : null;
            if ($last && array_intersect_key($last, $state) == $state) {
                continue;
            }
            if ($last) {
                $out[count($out) - 1]['to'] = CarbonImmutable::parse($d)->subDay()->toDateString();
            }
            $out[] = ['from' => $d, 'to' => null] + $state;
        }

        return array_map(fn ($s) => $s + ['state' => $s['from'] > $today->toDateString() ? 'scheduled' : (($s['to'] !== null && $s['to'] < $today->toDateString()) ? 'past' : 'current')], $out);
    }
}
