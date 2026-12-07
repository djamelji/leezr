<?php

namespace App\Modules\Workforce\Departures\Settlement;

use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveType;
use App\Core\Workforce\PayrollLine;
use App\Core\Workforce\PayrollRun;
use App\Modules\Workforce\Counting\CountingRules;
use App\Modules\Workforce\ReadModels\LeaveBalanceReadModel;
use Carbon\CarbonImmutable;

/**
 * ADR-942 (ADR-937 P2-B) — the end-of-contract settlement, COMPUTED (pure : nothing written) from :
 *   - the VALIDATED, dated rules only (CountingRules : applicable convention first, then the law extracted from the
 *     official text, ADR-925) — a rule « to review » or missing makes the item « not computable », never a guessed rate ;
 *   - the recorded data : contract(s), pay plan, departure (motif, dates, notice, decisions), leave ledger, the payroll
 *     lines already prepared ; framed manual inputs (reason + author) fill what Leezr does not hold (e.g. pay history
 *     before Leezr) and are shown as such.
 * States : computed (rule validated + data complete) · to_check (an amount exists but a fact must be confirmed) ·
 * not_computable (rule or data missing — the missing items are listed) · not_due (conditions not met, with the reason)
 * · in_payroll (paid by the regular pre-payroll : shown, never counted twice). All amounts are GROSS ; no net is computed.
 */
final class ExitSettlementEngine
{
    /** manual inputs a HR person may enter (cents unless stated), each with a reason */
    public const INPUTS = [
        'reference_monthly_pay' => 'list_cents',   // gross pay of the last months before the exit (most recent first)
        'leave_reference_gross' => 'cents',        // gross pay of the CURRENT paid-leave reference period (when the pre-payroll does not cover it)
        'leave_reference_gross_previous' => 'cents', // ADR-943 : gross pay of the PREVIOUS reference period (days carried over)
        'maintained_pay' => 'cents',               // pay the person would have earned during the untaken leave
        'total_gross_paid' => 'cents',             // fixed-term : total gross paid during the contract
        'agreed_indemnity' => 'cents',             // mutual termination : the amount in the signed agreement
        'fixed_term_exception' => 'enum',
        'other_element' => 'cents',                // bonus / variable / regularisation not held by Leezr (labelled)
        'proration_method' => 'enum',              // ADR-943 : the employer's method for an incomplete month, when no validated convention rule sets it
        'notice_requester' => 'enum',              // ADR-943 : a notice shortened by agreement — at whose request
        'suspensions_in_amount' => 'enum',         // ADR-943 : suspension periods in the seniority of the AMOUNT (the eligibility excludes them, L1234-11)
        'compensatory_rest_taken_minutes' => 'minutes', // ADR-943 : compulsory rest already taken (no Leezr counter of the taken rest)
        'hourly_rate' => 'cents',                  // ADR-943 : hourly rate to value the rest, when the pay plan is not hourly
    ];

    /** ADR-943 — the `source` of a market rule approved ONLY in an isolated recipe fixture (never a legal validation) */
    public const RECIPE_FIXTURE_SOURCE = 'recipe_fixture';

    /** ADR-943 — the closed lists of the enum inputs */
    public const ENUMS = [
        'fixed_term_exception' => ['none', 'seasonal_or_usage', 'student_holidays', 'refused_cdi', 'early_end_employee_misconduct_force_majeure', 'followed_by_cdi'],
        'proration_method' => ['calendar_days', 'working_days', 'workable_days'],
        'notice_requester' => ['employer', 'employee'],
        'suspensions_in_amount' => ['exclude', 'include'],
    ];

    /** ADR-943 — leave categories that SUSPEND the contract for the seniority (Leezr mapping, shown to HR) ; work accident, maternity… are not */
    public const SUSPENDING_CATEGORIES = ['sickness', 'personal', 'unauthorized'];

    public static function compute(Company $company, Employee $e, array $departure, array $inputs = []): array
    {
        $date = (string) $departure['termination_date'];
        $kind = (string) ($departure['end_kind'] ?? 'other');
        $contract = self::contract($e);
        $ctx = ['company' => $company, 'e' => $e, 'contract' => $contract, 'date' => $date, 'kind' => $kind, 'dep' => $departure, 'in' => $inputs,
            'history' => self::payHistory($e, $date)];

        $items = self::finalPay($ctx);
        $ctx['exit_month_gross'] = self::exitMonthGross($items);
        $items[] = self::paidLeave($ctx);
        if ($contract?->contract_type === 'cdd') {
            $items[] = self::fixedTerm($ctx);
        }
        if (in_array($kind, ['dismissal', 'conventional_break'], true)) {
            $items[] = self::dismissal($ctx);
        }
        if ($kind === 'conventional_break') {
            $items[] = self::conventionalBreak($ctx, collect($items)->firstWhere('key', 'dismissal_indemnity'));
        }
        if (in_array($kind, ['dismissal', 'resignation'], true)) {
            $items[] = $notice = self::notice($ctx);
            if (($leaveOnNotice = self::noticePaidLeave($ctx, $notice)) !== null) {
                $items[] = $leaveOnNotice;
            }
        }
        if ($kind === 'retirement') {
            $items[] = self::item('retirement_indemnity', null, 'not_computable', [], ['rule' => 'retirement_indemnity'], ['missing_rule']);
        }
        $items[] = self::compensatoryRest($ctx);
        if (isset($inputs['other_element'])) {
            $items[] = self::item('other_element', (int) $inputs['other_element']['value'], 'to_check', ['label' => $inputs['other_element']['label'] ?? null, 'input' => self::trace($inputs['other_element'])], ['data' => 'manual']);
        }

        return self::manualChecks($items);
    }

    /**
     * ADR-944 — no text of the Labour Code sets the pro rata method of an incomplete month : a method only the employer
     * stated (no validated convention / market rule) never yields an amount presented as compliant. The item stays
     * « to check » with `manual_check`, and so do the amounts derived from it (leave on the exit month, leave on notice,
     * end of fixed term) ; validating it needs an explicit manual verification (ExitSettlementService::validate).
     */
    private static function manualChecks(array $items): array
    {
        $by = collect($items)->keyBy('key');
        $manual = fn (string $k) => ! empty($by[$k]['justification']['manual_check'] ?? null);
        $derived = [];
        if ($manual('exit_month_proration')) {
            $derived += ['paid_leave_indemnity' => 'exit_month_proration', 'end_of_fixed_term_indemnity' => 'exit_month_proration'];
        }
        if ($manual('notice_indemnity')) {
            $derived['notice_paid_leave'] = 'notice_indemnity';
        }

        return array_map(function (array $i) use ($derived) {
            if (isset($derived[$i['key']]) && $i['gross_cents'] !== null && empty($i['justification']['manual_check'])) {
                $i['justification']['manual_check'] = ['derived_from' => $derived[$i['key']]];
            }
            if (! empty($i['justification']['manual_check']) && $i['state'] === 'computed') {
                $i['state'] = 'to_check';
            }

            return $i;
        }, $items);
    }

    // ── salary, overtime, variables : the regular pre-payroll of the exit month (never counted twice) ──
    // ADR-943 : the pre-payroll counts the whole month for a monthly salary ; an exit before the end of the period is
    // corrected by a separate « exit month pro rata » item (negative), by the method of the validated convention rule or,
    // failing that, the employer's stated method (calendar, working or workable days — holidays read from the Market calendar)
    private static function finalPay(array $c): array
    {
        $run = PayrollRun::withoutGlobalScopes()->where('company_id', $c['e']->company_id)->whereDate('period_start', '<=', $c['date'])->whereDate('period_end', '>=', $c['date'])->orderByDesc('id')->first();
        $line = $run ? PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $c['e']->id)->first() : null;
        if (! $run || ! $line) {
            return [self::item('final_pay', null, 'to_check', ['run_id' => $run?->id, 'period' => $run ? [$run->period_start->toDateString(), $run->period_end->toDateString()] : null],
                ['data' => 'payroll'], [$run ? 'payroll_line' : 'payroll_period'])];
        }
        $period = [$run->period_start->toDateString(), $run->period_end->toDateString()];
        $j = ['run_id' => $run->id, 'run_status' => $run->status, 'period' => $period,
            'gross_basis_cents' => (int) $line->gross_basis_cents, 'overtime_minutes' => (int) $line->total_overtime_minutes, 'breakdown' => $line->gross_breakdown];
        $monthly = ($line->compensation_snapshot['compensation_type'] ?? 'monthly') === 'monthly';
        if (! $monthly || $c['date'] >= $period[1]) {
            return [self::item('final_pay', (int) $line->gross_basis_cents, 'in_payroll', $j, ['data' => 'payroll_line', 'run_id' => $run->id], [])];
        }
        $final = self::item('final_pay', (int) $line->gross_basis_cents, 'in_payroll', $j + ['corrected_by' => 'exit_month_proration'], ['data' => 'payroll_line', 'run_id' => $run->id], []);
        $base = (int) ($line->base_salary_cents ?: ($line->compensation_snapshot['base_salary_cents'] ?? 0));
        $m = self::prorationMethod($c);
        $hire = $c['e']->hire_date?->toDateString();
        $from = $hire && $hire > $period[0] ? $hire : $period[0];
        $pj = ['period' => $period, 'paid_from' => $from, 'paid_to' => $c['date'], 'base_cents' => $base, 'method' => $m['method'], 'method_source' => $m['source'], 'method_input' => $m['input'], 'method_rule' => $m['rule']];
        if ($m['source'] === 'manual') {
            $pj['manual_check'] = ['reason' => 'method_not_set_by_rule'];
        }
        if (! $m['method'] || $base <= 0) {
            return [$final, self::item('exit_month_proration', null, 'not_computable', $pj, ['data' => 'payroll_line', 'run_id' => $run->id], [! $m['method'] ? 'proration_method' : 'pay_basis'])];
        }
        $den = self::countDays($c['company'], $m['method'], $period[0], $period[1]);
        $num = self::countDays($c['company'], $m['method'], $from, $c['date']);
        if ($den === null || $num === null || $den === 0) {
            return [$final, self::item('exit_month_proration', null, 'not_computable', $pj, ['data' => 'payroll_line', 'run_id' => $run->id], ['holiday_calendar'])];
        }
        $due = intdiv($base * $num + intdiv($den, 2), $den);
        $pj += ['days_paid' => $num, 'days_period' => $den, 'due_cents' => $due, 'formula' => "{$base} × {$num}/{$den} − {$base}"];

        return [$final, self::item('exit_month_proration', $due - $base, 'computed', $pj, ['data' => 'payroll_line', 'run_id' => $run->id, 'method' => $m['source']] + ($m['rule'] ? ['rule' => $m['rule']] : []), [])];
    }

    // ── paid-leave indemnity : one tenth vs pay maintained, the higher (L3141-24) ──
    // ADR-943 : the untaken days are split by reference period — the current one, and the days carried over from the previous
    // one (each valued on ITS gross pay) ; the gross of a period comes from the pre-payroll when it covers it, else a framed input.
    // The leave earned during an unworked notice is a separate item (noticePaidLeave).
    private static function paidLeave(array $c): array
    {
        $rule = CountingRules::read($c['company'], $c['contract'], $c['date'], 'paid_leave_indemnity');
        $type = LeaveType::withoutGlobalScopes()->where('company_id', $c['e']->company_id)->whereIn('code', ['annual_leave', 'cp', 'paid_leave'])->value('id');
        $year = (int) substr($c['date'], 0, 4);
        $bal = collect(LeaveBalanceReadModel::forEmployee((int) $c['e']->company_id, (int) $c['e']->id, $year))->firstWhere('leave_type_id', $type);
        $untaken = $bal ? (int) ($bal['usable'] ?? 0) : null; // hundredths of a day, same unit as the acquired right
        $acquired = $bal ? (int) ($bal['accrued'] ?? 0) : null;
        $carried = $bal ? max(0, (int) ($bal['carried_over'] ?? 0)) : 0;
        $j = ['untaken_hundredths' => $untaken, 'acquired_hundredths' => $acquired, 'carried_over_hundredths' => $carried, 'rule' => self::ruleRef($rule)];
        $missing = [];
        if (! $rule['usable']) {
            $missing[] = 'rule:paid_leave_indemnity';
        }
        if ($untaken === null) {
            $missing[] = 'leave_balance';
        }
        if ($untaken === 0) { // nothing left : not due (a fact) — shown as a zero only once the rule is validated
            return $rule['usable'] ? self::item('paid_leave_indemnity', 0, 'not_due', $j + ['reason' => 'no_untaken_leave'], self::origin($rule, 'leave_ledger'), [])
                : self::item('paid_leave_indemnity', null, 'not_computable', $j + ['reason' => 'no_untaken_leave'], self::origin($rule, 'leave_ledger'), $missing);
        }
        if ($missing) {
            return self::item('paid_leave_indemnity', null, 'not_computable', $j, self::origin($rule, 'leave_ledger'), $missing);
        }
        $periods = self::referencePeriods($c);
        $segments = [];
        $current = $untaken - $carried;
        if ($current > 0) {
            $segments[] = ['period' => 'current', 'days_hundredths' => $current, 'acquired_hundredths' => $acquired, 'dates' => $periods['current'],
                'gross' => self::periodGross($c, $periods['current'], 'leave_reference_gross')];
        }
        if ($carried > 0) {
            $prevBal = collect(LeaveBalanceReadModel::forEmployee((int) $c['e']->company_id, (int) $c['e']->id, $year - 1))->firstWhere('leave_type_id', $type);
            $segments[] = ['period' => 'previous', 'days_hundredths' => $carried, 'acquired_hundredths' => $prevBal ? (int) ($prevBal['accrued'] ?? 0) : 0, 'dates' => $periods['previous'],
                'gross' => self::periodGross($c, $periods['previous'], 'leave_reference_gross_previous')];
        }
        $t = $rule['value']['tenth'];
        $tenth = 0;
        foreach ($segments as $i => $sg) {
            if ($sg['gross']['cents'] === null) {
                $missing[] = $sg['period'] === 'current' ? 'leave_reference_gross' : 'leave_reference_gross_previous';

                continue;
            }
            if ($sg['acquired_hundredths'] <= 0) {
                $missing[] = 'previous_period_acquired';

                continue;
            }
            $v = intdiv($sg['gross']['cents'] * $t['numerator'] * $sg['days_hundredths'], $t['denominator'] * $sg['acquired_hundredths']);
            $segments[$i]['tenth_cents'] = $v;
            $segments[$i]['formula'] = "{$sg['gross']['cents']} × {$t['numerator']}/{$t['denominator']} × {$sg['days_hundredths']}/{$sg['acquired_hundredths']}";
            $tenth += $v;
        }
        $j['segments'] = $segments;
        if ($missing) {
            return self::item('paid_leave_indemnity', null, 'not_computable', $j, self::origin($rule, 'leave_ledger'), $missing);
        }
        $j['tenth_cents'] = $tenth;
        $maintained = $c['in']['maintained_pay'] ?? null;
        if (! $maintained) {
            return self::item('paid_leave_indemnity', $tenth, 'to_check', $j, self::origin($rule, 'leave_ledger'), ['maintained_pay']);
        }
        $j += ['maintained_cents' => (int) $maintained['value'], 'maintained_input' => self::trace($maintained), 'retained' => $tenth >= (int) $maintained['value'] ? 'tenth' : 'maintained_pay'];

        return self::item('paid_leave_indemnity', max($tenth, (int) $maintained['value']), 'computed', $j, self::origin($rule, 'leave_ledger'), []);
    }

    /** the current and previous paid-leave reference periods at the exit (validated start, R3141-4 or the convention) */
    private static function referencePeriods(array $c): array
    {
        $r = CountingRules::read($c['company'], $c['contract'], $c['date'], 'leave_reference_period');
        if (! $r['usable'] || empty($r['value']['start'])) {
            return ['current' => null, 'previous' => null];
        }
        [$mm, $dd] = array_map('intval', explode('-', (string) $r['value']['start']));
        $d = CarbonImmutable::parse($c['date']);
        $start = CarbonImmutable::create($d->year, $mm, $dd);
        if ($start->gt($d)) {
            $start = $start->subYear();
        }

        return ['current' => [$start->toDateString(), $c['date']], 'previous' => [$start->subYear()->toDateString(), $start->subDay()->toDateString()]];
    }

    /** the gross pay of a period : the framed input first, else the pre-payroll lines when they cover every month of it
     *  (for the current period : the months before the exit + the exit month as corrected by its pro rata) */
    private static function periodGross(array $c, ?array $period, string $inputKey): array
    {
        if (isset($c['in'][$inputKey])) {
            return ['cents' => (int) $c['in'][$inputKey]['value'], 'source' => 'manual', 'input' => self::trace($c['in'][$inputKey])];
        }
        if (! $period) {
            return ['cents' => null, 'source' => null];
        }
        $from = $c['e']->hire_date?->toDateString();
        $start = $from && $from > $period[0] ? $from : $period[0];
        $touched = self::monthsTouched($start, $period[1]);
        $endsAtExit = $period[1] === $c['date'];
        $lines = array_values(array_filter($c['history'], fn ($r) => $r['period'][1] >= $start && $r['period'][1] <= $period[1]));
        $needed = $endsAtExit ? $touched - 1 : $touched;
        if (count($lines) < $needed || ($endsAtExit && ($c['exit_month_gross'] ?? null) === null)) {
            return ['cents' => null, 'source' => null, 'months_available' => count($lines) + ($endsAtExit && ($c['exit_month_gross'] ?? null) !== null ? 1 : 0), 'months_needed' => $touched];
        }
        $sum = array_sum(array_column($lines, 'gross_cents')) + ($endsAtExit ? (int) $c['exit_month_gross'] : 0);

        return ['cents' => $sum, 'source' => 'payroll_lines', 'months' => $touched];
    }

    private static function monthsTouched(string $from, string $to): int
    {
        $a = CarbonImmutable::parse($from);
        $b = CarbonImmutable::parse($to);

        return max(0, ($b->year * 12 + $b->month) - ($a->year * 12 + $a->month) + 1);
    }

    /** ADR-943 — the exit month's gross as the pre-payroll holds it, corrected by its pro rata (null : not known yet) */
    private static function exitMonthGross(array $items): ?int
    {
        $by = collect($items)->keyBy('key');
        if (($by['final_pay']['state'] ?? null) !== 'in_payroll') {
            return null;
        }
        if ($by->has('exit_month_proration') && $by['exit_month_proration']['gross_cents'] === null) {
            return null;
        }

        return (int) $by['final_pay']['gross_cents'] + (int) ($by['exit_month_proration']['gross_cents'] ?? 0);
    }

    // ── end of fixed-term indemnity : % of the total gross paid, unless an exception (L1243-8, L1243-10) ──
    private static function fixedTerm(array $c): array
    {
        $rule = CountingRules::read($c['company'], $c['contract'], $c['date'], 'end_of_fixed_term_indemnity');
        $exception = $c['in']['fixed_term_exception']['value'] ?? null;
        $j = ['rule' => self::ruleRef($rule), 'exception' => $exception, 'contract' => [$c['contract']->start_date?->toDateString(), $c['contract']->end_date?->toDateString()]];
        if (! $rule['usable']) {
            return self::item('end_of_fixed_term_indemnity', null, 'not_computable', $j, self::origin($rule, 'contract'), ['rule:end_of_fixed_term_indemnity']);
        }
        if ($exception === null) {
            return self::item('end_of_fixed_term_indemnity', null, 'to_check', $j, self::origin($rule, 'contract'), ['fixed_term_exception']); // the HR answer is required
        }
        if ($exception !== 'none') {
            return self::item('end_of_fixed_term_indemnity', 0, 'not_due', $j + ['reason' => $exception], self::origin($rule, 'contract'), []);
        }
        // ADR-943 : the gross paid over the WHOLE contract — the months before the exit and the exit month itself (as corrected
        // by its pro rata) ; the previous computation left the exit month out
        $paid = self::periodGross($c, [$c['contract']->start_date?->toDateString() ?? $c['date'], $c['date']], 'total_gross_paid');
        if ($paid['cents'] === null) {
            return self::item('end_of_fixed_term_indemnity', null, 'not_computable', $j + ['history_months' => $paid['months_available'] ?? count($c['history']), 'months_needed' => $paid['months_needed'] ?? null], self::origin($rule, 'payroll_lines'), ['total_gross_paid']);
        }
        $base = $paid['cents'];
        $pct = (int) $rule['value']['percent'];
        $j += ['base_cents' => (int) $base, 'base_input' => self::trace($c['in']['total_gross_paid'] ?? null), 'formula' => "{$base} × {$pct} %"];

        return self::item('end_of_fixed_term_indemnity', intdiv((int) $base * $pct, 100), 'computed', $j, self::origin($rule, isset($c['in']['total_gross_paid']) ? 'manual' : 'payroll_lines'), []);
    }

    // ── dismissal indemnity : legal (L1234-9, R1234-2, R1234-4) vs conventional when validated, the higher ──
    private static function dismissal(array $c): array
    {
        $legal = CountingRules::read($c['company'], $c['contract'], $c['date'], 'dismissal_indemnity_legal');
        $conv = CountingRules::read($c['company'], $c['contract'], $c['date'], 'dismissal_indemnity_conventional');
        $dep = $c['dep'];
        $j = ['rule' => self::ruleRef($legal), 'conventional_rule' => self::ruleRef($conv)];
        if (! $legal['usable']) {
            return self::item('dismissal_indemnity', null, 'not_computable', $j, self::origin($legal, 'contract'), ['rule:dismissal_indemnity_legal']);
        }
        if (($dep['notice_decision'] ?? null) === 'gross_misconduct' && $c['kind'] === 'dismissal') {
            return self::item('dismissal_indemnity', 0, 'not_due', $j + ['reason' => 'gross_misconduct'], self::origin($legal, 'departure'), []);
        }
        if ($c['contract']?->contract_type !== 'cdi') {
            return self::item('dismissal_indemnity', 0, 'not_due', $j + ['reason' => 'not_permanent_contract'], self::origin($legal, 'contract'), []);
        }
        $hire = $c['e']->hire_date?->toDateString();
        $notified = $dep['details']['notified_at'] ?? $dep['notified_at'] ?? ($dep['details']['agreement_signed_at'] ?? $c['date']);
        // seniority for the amount : until the end of the notice (worked or not) ; complete months
        $end = (! empty($dep['notice']['required_end']) && $dep['notice']['required_end'] > $c['date']) ? $dep['notice']['required_end'] : $c['date'];
        // ADR-943 — suspension periods (leave of a suspending category, listed) : excluded from the ELIGIBILITY duration by the
        // validated rule (L1234-11) ; for the AMOUNT, the HR answer (exclude / include, with a reason) is required — never assumed
        $susp = self::suspensionPeriods($c['e'], $hire, $end);
        $before = array_sum(array_map(fn ($p) => self::overlapDays($p, $hire, $notified), $susp));
        $all = array_sum(array_column($susp, 'days'));
        $excludeForEligibility = ! empty($legal['value']['suspension_excluded_from_eligibility']);
        $eligible = self::months($hire, CarbonImmutable::parse($notified)->subDays($excludeForEligibility ? $before : 0)->toDateString());
        $treat = $c['in']['suspensions_in_amount']['value'] ?? null;
        $months = self::months($hire, CarbonImmutable::parse($end)->addDay()->subDays($treat === 'exclude' ? $all : 0)->toDateString());
        $missing = $susp && $treat === null ? ['suspensions_in_amount'] : [];
        $j += ['hire_date' => $hire, 'seniority_end' => $end, 'seniority_months' => $months, 'eligibility_months' => $eligible,
            'suspensions' => $susp, 'suspension_days' => $all, 'suspension_days_before_notice' => $before, 'suspensions_in_amount' => $treat,
            'suspensions_input' => self::trace($c['in']['suspensions_in_amount'] ?? null)];
        $min = (int) $legal['value']['min_seniority_months'];
        if ($eligible < $min) {
            return self::item('dismissal_indemnity', 0, 'not_due', $j + ['reason' => 'seniority_below_minimum', 'minimum_months' => $min], self::origin($legal, 'contract'), []);
        }
        $ref = self::referenceSalary($c, (array) $legal['value']['reference_salary']);
        if ($ref['cents'] === null) {
            return self::item('dismissal_indemnity', null, 'not_computable', $j + ['reference' => $ref], self::origin($legal, 'payroll_lines'), array_merge($missing, ['reference_monthly_pay']));
        }
        $amount = self::tiers($ref['cents'], $months, (array) $legal['value']['tiers']);
        $j += ['reference' => $ref, 'legal_cents' => $amount, 'formula' => self::tiersFormula($ref['cents'], $months, (array) $legal['value']['tiers'])];
        $origin = self::origin($legal, $ref['source']);
        if ($conv['usable'] && ! empty($conv['value']['tiers'])) {
            $conventional = self::tiers($ref['cents'], $months, (array) $conv['value']['tiers']);
            $j += ['conventional_cents' => $conventional, 'retained' => $conventional > $amount ? 'conventional' : 'legal'];
            $amount = max($amount, $conventional);
            $origin['conventional'] = self::ruleRef($conv);
        } elseif ($conv['status'] !== 'missing') {
            $missing[] = 'rule:dismissal_indemnity_conventional'; // a conventional provision exists, not validated : the legal amount is a minimum
        }

        return self::item('dismissal_indemnity', $amount, $missing ? 'to_check' : 'computed', $j, $origin, $missing);
    }

    // ── mutual termination : the agreed amount, at least the legal dismissal indemnity ; not final before approval ──
    private static function conventionalBreak(array $c, ?array $dismissal): array
    {
        $rule = CountingRules::read($c['company'], $c['contract'], $c['date'], 'conventional_break');
        $agreed = $c['in']['agreed_indemnity'] ?? null;
        $hom = $c['dep']['details']['homologation_at'] ?? null;
        $j = ['rule' => self::ruleRef($rule), 'minimum_cents' => $dismissal['gross_cents'] ?? null, 'homologation_at' => $hom,
            'agreement_signed_at' => $c['dep']['details']['agreement_signed_at'] ?? null, 'agreed_input' => self::trace($agreed)];
        $missing = [];
        if (! $rule['usable']) {
            $missing[] = 'rule:conventional_break';
        }
        if (! $hom) {
            $missing[] = 'homologation'; // L1237-13 : not final before the approval
        } elseif ($c['date'] <= $hom) {
            $missing[] = 'end_after_homologation';
        }
        if (! $agreed) {
            $missing[] = 'agreed_indemnity';
        }
        if ($agreed && isset($dismissal['gross_cents']) && $dismissal['gross_cents'] !== null && (int) $agreed['value'] < (int) $dismissal['gross_cents']) {
            $missing[] = 'below_legal_minimum';
        }

        return self::item('conventional_break_indemnity', $agreed ? (int) $agreed['value'] : null, $missing ? ($agreed ? 'to_check' : 'not_computable') : 'computed', $j, self::origin($rule, 'manual'), $missing);
    }

    // ── notice indemnity (L1234-5) : due when the notice is not worked at the employer's decision, never for gross misconduct ──
    // ADR-943 : whole months at the monthly pay ; an incomplete month by the pro rata method (convention rule or the
    // employer's stated method) ; a notice shortened « by agreement » needs to know who asked (the employee : not due)
    private static function notice(array $c): array
    {
        $rule = CountingRules::read($c['company'], $c['contract'], $c['date'], 'notice_indemnity');
        $decision = $c['dep']['notice_decision'] ?? null;
        $requiredEnd = $c['dep']['notice']['required_end'] ?? null;
        $requester = $c['in']['notice_requester'] ?? null;
        $j = ['rule' => self::ruleRef($rule), 'decision' => $decision, 'notice_end' => $requiredEnd, 'last_day' => $c['date'], 'notice' => $c['dep']['notice'] ?? null,
            'requester' => $requester['value'] ?? null, 'requester_input' => self::trace($requester)];
        // ADR-945 : nothing is assumed — an unknown notice duration is checked by hand ; an uncovered notice needs the decision
        if (! $requiredEnd) {
            return self::item('notice_indemnity', 0, 'to_check', $j + ['reason' => 'notice_unknown', 'manual_check' => ['reason' => 'notice_duration_unknown']], self::origin($rule, 'departure'), []);
        }
        if ($requiredEnd <= $c['date']) {
            return self::item('notice_indemnity', 0, 'not_due', $j + ['reason' => 'notice_worked'], self::origin($rule, 'departure'), []); // the notice is worked : nothing to compensate
        }
        if ($decision === null) {
            return self::item('notice_indemnity', null, 'not_computable', $j, self::origin($rule, 'departure'), ['notice_decision']);
        }
        if ($decision === 'gross_misconduct') {
            return self::item('notice_indemnity', 0, 'not_due', $j + ['reason' => 'gross_misconduct'], self::origin($rule, 'departure'), []);
        }
        if ($decision === 'agreed_by_both') {
            if ($requester === null) {
                return self::item('notice_indemnity', null, 'to_check', $j, self::origin($rule, 'departure'), ['notice_requester']);
            }
            if ($requester['value'] === 'employee') {
                return self::item('notice_indemnity', 0, 'not_due', $j + ['reason' => 'employee_request'], self::origin($rule, 'departure'), []); // a dispensation the employee asked for
            }
        }
        if (! $rule['usable']) {
            return self::item('notice_indemnity', null, 'not_computable', $j, self::origin($rule, 'departure'), ['rule:notice_indemnity']);
        }
        $pay = $c['contract']?->currentCompensation;
        if (! $pay || ($pay->compensation_type ?? 'monthly') !== 'monthly' || ! $pay->base_salary_cents) {
            return self::item('notice_indemnity', null, 'not_computable', $j, self::origin($rule, 'pay_plan'), ['pay_basis']);
        }
        $base = (int) $pay->base_salary_cents;
        $from = CarbonImmutable::parse($c['date'])->addDay();
        $to = CarbonImmutable::parse($requiredEnd);
        if ($from->day === $to->addDay()->day) { // whole months : no pro rata method needed
            $months = (int) $from->diffInMonths($to->addDay());
            $j += ['monthly_cents' => $base, 'months' => $months, 'formula' => "{$base} × {$months}"];

            return self::item('notice_indemnity', $base * $months, 'computed', $j, self::origin($rule, 'pay_plan'), []);
        }
        $m = self::prorationMethod($c);
        $j += ['monthly_cents' => $base, 'method' => $m['method'], 'method_source' => $m['source'], 'method_input' => $m['input'], 'method_rule' => $m['rule']];
        if ($m['source'] === 'manual') {
            $j['manual_check'] = ['reason' => 'method_not_set_by_rule'];
        }
        if (! $m['method']) {
            return self::item('notice_indemnity', null, 'not_computable', $j, self::origin($rule, 'pay_plan'), ['proration_method']);
        }
        $segments = [];
        $total = 0;
        for ($d = $from->startOfMonth(); $d->lte($to); $d = $d->addMonth()) {
            $ms = $d->startOfMonth();
            $me = $d->endOfMonth()->startOfDay();
            $sf = $from->gt($ms) ? $from : $ms;
            $st = $to->lt($me) ? $to : $me;
            if ($sf->eq($ms) && $st->eq($me)) {
                $segments[] = ['from' => $sf->toDateString(), 'to' => $st->toDateString(), 'whole_month' => true, 'cents' => $base];
                $total += $base;

                continue;
            }
            $num = self::countDays($c['company'], $m['method'], $sf->toDateString(), $st->toDateString());
            $den = self::countDays($c['company'], $m['method'], $ms->toDateString(), $me->toDateString());
            if ($num === null || $den === null || $den === 0) {
                return self::item('notice_indemnity', null, 'not_computable', $j + ['segments' => $segments], self::origin($rule, 'pay_plan'), ['holiday_calendar']);
            }
            $v = intdiv($base * $num + intdiv($den, 2), $den);
            $segments[] = ['from' => $sf->toDateString(), 'to' => $st->toDateString(), 'days' => $num, 'month_days' => $den, 'cents' => $v, 'formula' => "{$base} × {$num}/{$den}"];
            $total += $v;
        }
        $j += ['segments' => $segments, 'formula' => implode(' + ', array_map(fn ($sg) => $sg['formula'] ?? (string) $sg['cents'], $segments))];

        return self::item('notice_indemnity', $total, 'computed', $j, self::origin($rule, 'pay_plan'), []);
    }

    // ── ADR-943 : the paid leave earned during the unworked notice (« indemnité de congés payés comprise », L1234-5) :
    // the validated tenth (L3141-24) applied to the notice indemnity, shown apart so it is never mixed with the other leave ──
    private static function noticePaidLeave(array $c, array $notice): ?array
    {
        if (($notice['gross_cents'] ?? null) === 0 || (($notice['gross_cents'] ?? 0) <= 0 && $notice['state'] !== 'not_computable' && $notice['state'] !== 'to_check')) {
            return null; // nothing compensated, nothing earned on it
        }
        $leave = CountingRules::read($c['company'], $c['contract'], $c['date'], 'paid_leave_indemnity');
        $nrule = CountingRules::read($c['company'], $c['contract'], $c['date'], 'notice_indemnity');
        $j = ['rule' => self::ruleRef($leave), 'notice_rule' => self::ruleRef($nrule), 'notice_cents' => $notice['gross_cents']];
        $missing = [];
        if (! $leave['usable']) {
            $missing[] = 'rule:paid_leave_indemnity';
        }
        if (! $nrule['usable']) {
            $missing[] = 'rule:notice_indemnity';
        }
        if ($notice['gross_cents'] === null) {
            $missing[] = 'notice_indemnity';
        }
        if ($missing) {
            return self::item('notice_paid_leave', null, 'not_computable', $j, self::origin($leave, 'notice'), $missing);
        }
        if (empty($nrule['value']['includes_paid_leave'])) {
            return null;
        }
        $t = $leave['value']['tenth'];
        $v = intdiv((int) $notice['gross_cents'] * $t['numerator'], $t['denominator']);

        return self::item('notice_paid_leave', $v, 'computed', $j + ['formula' => "{$notice['gross_cents']} × {$t['numerator']}/{$t['denominator']}"], self::origin($leave, 'notice'), []);
    }

    // ── ADR-943 : compulsory rest earned beyond the overtime quota and not taken (D3121-23) — the earned rest is READ from
    // the pre-payroll (the quota assessment of each line, OvertimeQuota) ; the rest already taken has no Leezr counter : HR states it ──
    private static function compensatoryRest(array $c): array
    {
        $rule = CountingRules::read($c['company'], $c['contract'], $c['date'], 'compensatory_rest_indemnity');
        $quota = CountingRules::read($c['company'], $c['contract'], $c['date'], 'overtime_annual_quota');
        $year = substr($c['date'], 0, 4);
        $lines = PayrollLine::withoutGlobalScopes()->where('workforce_payroll_lines.company_id', $c['e']->company_id)->where('employee_id', $c['e']->id)
            ->join('workforce_payroll_runs as r', 'r.id', '=', 'workforce_payroll_lines.payroll_run_id')->whereYear('r.period_start', $year)
            ->whereIn('r.status', [PayrollRun::STATUS_COMPUTED, PayrollRun::STATUS_VALIDATED, PayrollRun::STATUS_EXPORTED])
            ->get(['workforce_payroll_lines.anomalies', 'r.period_start']);
        $earned = 0;
        $unknown = false;
        foreach ($lines as $l) {
            foreach ((array) $l->anomalies as $a) {
                if (($a['type'] ?? null) === 'overtime_quota_exceeded') {
                    ($a['rest_minutes'] ?? null) === null ? $unknown = true : $earned += (int) $a['rest_minutes'];
                }
            }
        }
        $j = ['rule' => self::ruleRef($rule), 'quota_rule' => self::ruleRef($quota), 'year' => (int) $year, 'lines' => $lines->count(), 'earned_minutes' => $earned];
        if ($lines->isEmpty()) {
            return self::item('compensatory_rest', null, 'not_computable', $j, self::origin($rule, 'payroll_lines'), ['rest_counter']);
        }
        if (! $quota['usable'] || $unknown) {
            return self::item('compensatory_rest', null, 'not_computable', $j, self::origin($rule, 'payroll_lines'), [! $quota['usable'] ? 'rule:overtime_annual_quota' : 'rule:overtime_compensatory_rest']);
        }
        if ($earned === 0) {
            return self::item('compensatory_rest', 0, 'not_due', $j + ['reason' => 'no_rest_earned'], self::origin($rule, 'payroll_lines'), []);
        }
        $missing = $rule['usable'] ? [] : ['rule:compensatory_rest_indemnity'];
        $taken = $c['in']['compensatory_rest_taken_minutes'] ?? null;
        $pay = $c['contract']?->currentCompensation;
        $hourly = ($pay?->compensation_type === 'hourly' && $pay->hourly_rate_cents) ? ['cents' => (int) $pay->hourly_rate_cents, 'source' => 'pay_plan']
            : (isset($c['in']['hourly_rate']) ? ['cents' => (int) $c['in']['hourly_rate']['value'], 'source' => 'manual', 'input' => self::trace($c['in']['hourly_rate'])] : null);
        if ($taken === null) {
            $missing[] = 'compensatory_rest_taken_minutes';
        }
        if ($hourly === null) {
            $missing[] = 'hourly_rate';
        }
        $j += ['taken_minutes' => $taken['value'] ?? null, 'taken_input' => self::trace($taken), 'hourly' => $hourly];
        if ($missing) {
            return self::item('compensatory_rest', null, 'not_computable', $j, self::origin($rule, 'payroll_lines'), $missing);
        }
        $left = max(0, $earned - (int) $taken['value']);
        if ($left === 0) {
            return self::item('compensatory_rest', 0, 'not_due', $j + ['reason' => 'rest_taken', 'left_minutes' => 0], self::origin($rule, 'payroll_lines'), []);
        }
        $v = intdiv($left * $hourly['cents'] + 30, 60);

        return self::item('compensatory_rest', $v, 'computed', $j + ['left_minutes' => $left, 'formula' => "{$hourly['cents']} × {$left}/60"], self::origin($rule, 'payroll_lines'), []);
    }

    // ── helpers ──
    /** ADR-943 — the pro rata method of an incomplete month : a validated convention / market rule first, else the employer's stated method */
    private static function prorationMethod(array $c): array
    {
        $r = CountingRules::read($c['company'], $c['contract'], $c['date'], 'exit_proration_method');
        if ($r['usable'] && in_array($r['value']['method'] ?? null, self::ENUMS['proration_method'], true)) {
            return ['method' => $r['value']['method'], 'source' => 'rule', 'input' => null, 'rule' => self::ruleRef($r)];
        }
        $in = $c['in']['proration_method'] ?? null;

        return ['method' => $in['value'] ?? null, 'source' => $in ? 'manual' : null, 'input' => self::trace($in), 'rule' => null];
    }

    /** days of [from, to] counted by the method ; null when the method needs the Market's holiday calendar and it has none */
    private static function countDays(Company $company, string $method, string $from, string $to): ?int
    {
        $n = 0;
        $cal = [];
        for ($d = CarbonImmutable::parse($from), $end = CarbonImmutable::parse($to); $d->lte($end); $d = $d->addDay()) {
            if ($method === 'calendar_days') {
                $n++;

                continue;
            }
            if (! array_key_exists($d->year, $cal)) {
                $cal[$d->year] = \App\Core\Markets\PublicHolidays::calendarFor($company->market_key, $d->year);
            }
            if ($cal[$d->year] === null) {
                return null;
            }
            if ($d->dayOfWeekIso <= ($method === 'working_days' ? 5 : 6) && ! isset($cal[$d->year][$d->toDateString()])) {
                $n++;
            }
        }

        return $n;
    }

    private static function referenceSalary(array $c, array $how): array
    {
        $months = isset($c['in']['reference_monthly_pay']) ? array_map('intval', (array) $c['in']['reference_monthly_pay']['value']) : array_column($c['history'], 'gross_cents');
        $source = isset($c['in']['reference_monthly_pay']) ? 'manual' : 'payroll_lines';
        $seniority = self::months($c['e']->hire_date?->toDateString(), $c['date']);
        $need = min((int) $how['average_months'], max(1, $seniority));
        if (count($months) < $need) {
            return ['cents' => null, 'months_available' => count($months), 'months_needed' => $need, 'source' => $source];
        }
        $avgN = intdiv(array_sum(array_slice($months, 0, $need)), $need);
        $last = (int) $how['third_of_last_months'];
        $third = count($months) >= $last ? intdiv(array_sum(array_slice($months, 0, $last)), $last) : null;

        return ['cents' => max($avgN, (int) $third), 'average_cents' => $avgN, 'average_months' => $need, 'third_cents' => $third,
            'retained' => $third !== null && $third > $avgN ? 'third_of_last_months' : 'average', 'source' => $source, 'input' => self::trace($c['in']['reference_monthly_pay'] ?? null)];
    }

    /** reference × Σ tranche (years in tranche × numerator/denominator), on complete months (an incomplete year counts pro rata) */
    private static function tiers(int $ref, int $months, array $tiers): int
    {
        $num = 0; // in (cents × months) / (12 × denominator) units, summed exactly
        $total = 0.0;
        foreach ($tiers as $t) {
            $from = (int) $t['from_years'] * 12;
            $to = $t['to_years'] === null ? PHP_INT_MAX : (int) $t['to_years'] * 12;
            $in = max(0, min($months, $to) - $from);
            $total += $ref * $in * (int) $t['numerator'] / (12 * (int) $t['denominator']);
        }

        return (int) round($total);
    }

    private static function tiersFormula(int $ref, int $months, array $tiers): string
    {
        $parts = [];
        foreach ($tiers as $t) {
            $from = (int) $t['from_years'] * 12;
            $to = $t['to_years'] === null ? PHP_INT_MAX : (int) $t['to_years'] * 12;
            $in = max(0, min($months, $to) - $from);
            if ($in > 0) {
                $parts[] = "{$ref} × {$t['numerator']}/{$t['denominator']} × {$in}/12";
            }
        }

        return implode(' + ', $parts);
    }

    /** gross of the prepared payroll lines before the exit, most recent first : [{period, gross_cents}] */
    private static function payHistory(Employee $e, string $date): array
    {
        return PayrollLine::withoutGlobalScopes()->where('workforce_payroll_lines.company_id', $e->company_id)->where('employee_id', $e->id)
            ->join('workforce_payroll_runs as r', 'r.id', '=', 'workforce_payroll_lines.payroll_run_id')
            ->whereIn('r.status', [PayrollRun::STATUS_COMPUTED, PayrollRun::STATUS_VALIDATED, PayrollRun::STATUS_EXPORTED])
            ->whereDate('r.period_end', '<', $date)->orderByDesc('r.period_end')->limit(36)
            ->get(['r.period_start', 'r.period_end', 'workforce_payroll_lines.gross_basis_cents'])
            ->map(fn ($l) => ['period' => [substr((string) $l->period_start, 0, 10), substr((string) $l->period_end, 0, 10)], 'gross_cents' => (int) $l->gross_basis_cents])->all();
    }

    private static function months(?string $from, ?string $to): int
    {
        return $from && $to && $to > $from ? (int) CarbonImmutable::parse($from)->diffInMonths(CarbonImmutable::parse($to)) : 0;
    }

    /** ADR-943 — approved / taken leave of a suspending category (or unpaid without category) overlapping [from, to] : [{from, to, days, type}] */
    private static function suspensionPeriods(Employee $e, ?string $from, string $to): array
    {
        if (! $from) {
            return [];
        }

        return \App\Core\Workforce\LeaveRequest::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereIn('status', ['approved', 'consumed'])->whereDate('date_from', '<=', $to)->whereDate('date_to', '>=', $from)
            ->whereHas('leaveType', fn ($q) => $q->where(fn ($g) => $g->whereIn('category', self::SUSPENDING_CATEGORIES)->orWhere(fn ($w) => $w->whereNull('category')->where('is_paid', false))))
            ->with('leaveType:id,code,name,category')->orderBy('date_from')->get()
            ->map(function ($r) use ($from, $to) {
                $p = ['from' => max($r->date_from->toDateString(), $from), 'to' => min($r->date_to->toDateString(), $to)];

                return $p + ['days' => (int) CarbonImmutable::parse($p['from'])->diffInDays(CarbonImmutable::parse($p['to'])) + 1, 'type' => $r->leaveType?->name, 'category' => $r->leaveType?->category];
            })->values()->all();
    }

    private static function overlapDays(array $p, string $from, string $to): int
    {
        $a = max($p['from'], $from);
        $b = min($p['to'], $to);

        return $a > $b ? 0 : (int) CarbonImmutable::parse($a)->diffInDays(CarbonImmutable::parse($b)) + 1;
    }

    private static function contract(Employee $e): ?EmploymentContract
    {
        return EmploymentContract::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereIn('status', [EmploymentContract::STATUS_ACTIVE, EmploymentContract::STATUS_SUSPENDED, EmploymentContract::STATUS_TERMINATED])
            ->orderByDesc('start_date')->first();
    }

    private static function ruleRef(array $r): array
    {
        // ADR-943 : a rule approved only inside an isolated recipe fixture is flagged — never presented as a real legal validation
        return ['status' => $r['status'], 'layer' => $r['layer'], 'reference' => $r['reference'], 'effective_from' => $r['effective_from'] ?? null]
            + (($r['source'] ?? null) === self::RECIPE_FIXTURE_SOURCE ? ['demo' => true] : []);
    }

    private static function origin(array $rule, string $data): array
    {
        return ['rule' => self::ruleRef($rule), 'data' => $data];
    }

    private static function trace(?array $input): ?array
    {
        return $input ? array_intersect_key($input, array_flip(['reason', 'by', 'at'])) : null;
    }

    private static function item(string $key, ?int $cents, string $state, array $justification, array $origin, array $missing): array
    {
        return ['key' => $key, 'gross_cents' => $cents, 'state' => $state, 'justification' => $justification, 'origin' => $origin, 'missing' => array_values(array_unique($missing))];
    }
}
