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
        'leave_reference_gross' => 'cents',        // gross pay of the paid-leave reference period
        'maintained_pay' => 'cents',               // pay the person would have earned during the untaken leave
        'total_gross_paid' => 'cents',             // fixed-term : total gross paid during the contract
        'agreed_indemnity' => 'cents',             // mutual termination : the amount in the signed agreement
        'fixed_term_exception' => 'enum',          // none | seasonal_or_usage | student_holidays | refused_cdi | early_end_employee_misconduct_force_majeure | followed_by_cdi
        'other_element' => 'cents',                // bonus / variable / regularisation not held by Leezr (labelled)
    ];

    public static function compute(Company $company, Employee $e, array $departure, array $inputs = []): array
    {
        $date = (string) $departure['termination_date'];
        $kind = (string) ($departure['end_kind'] ?? 'other');
        $contract = self::contract($e);
        $ctx = ['company' => $company, 'e' => $e, 'contract' => $contract, 'date' => $date, 'kind' => $kind, 'dep' => $departure, 'in' => $inputs,
            'history' => self::payHistory($e, $date)];

        $items = [self::finalPay($ctx), self::paidLeave($ctx)];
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
            $items[] = self::notice($ctx);
        }
        if ($kind === 'retirement') {
            $items[] = self::item('retirement_indemnity', null, 'not_computable', [], ['rule' => 'retirement_indemnity'], ['missing_rule']);
        }
        $items[] = self::item('compensatory_rest', null, 'not_computable', [], ['data' => 'none'], ['rest_counter']);
        if (isset($inputs['other_element'])) {
            $items[] = self::item('other_element', (int) $inputs['other_element']['value'], 'to_check', ['label' => $inputs['other_element']['label'] ?? null, 'input' => self::trace($inputs['other_element'])], ['data' => 'manual']);
        }

        return $items;
    }

    // ── salary, overtime, variables : the regular pre-payroll of the exit month (never counted twice) ──
    private static function finalPay(array $c): array
    {
        $run = PayrollRun::withoutGlobalScopes()->where('company_id', $c['e']->company_id)->whereDate('period_start', '<=', $c['date'])->whereDate('period_end', '>=', $c['date'])->orderByDesc('id')->first();
        $line = $run ? PayrollLine::withoutGlobalScopes()->where('payroll_run_id', $run->id)->where('employee_id', $c['e']->id)->first() : null;
        if (! $run || ! $line) {
            return self::item('final_pay', null, 'to_check', ['run_id' => $run?->id, 'period' => $run ? [$run->period_start->toDateString(), $run->period_end->toDateString()] : null],
                ['data' => 'payroll'], [$run ? 'payroll_line' : 'payroll_period']);
        }
        $j = ['run_id' => $run->id, 'run_status' => $run->status, 'period' => [$run->period_start->toDateString(), $run->period_end->toDateString()],
            'gross_basis_cents' => (int) $line->gross_basis_cents, 'overtime_minutes' => (int) $line->total_overtime_minutes, 'breakdown' => $line->gross_breakdown];
        // the pre-payroll counts the whole period for a monthly salary : an exit before its end needs a pro rata (method to validate)
        $missing = $c['date'] < $run->period_end->toDateString() && ($line->compensation_snapshot['compensation_type'] ?? 'monthly') === 'monthly' ? ['exit_proration_method'] : [];

        return self::item('final_pay', (int) $line->gross_basis_cents, $missing ? 'to_check' : 'in_payroll', $j, ['data' => 'payroll_line', 'run_id' => $run->id], $missing);
    }

    // ── paid-leave indemnity : one tenth vs pay maintained, the higher (L3141-24) ──
    private static function paidLeave(array $c): array
    {
        $rule = CountingRules::read($c['company'], $c['contract'], $c['date'], 'paid_leave_indemnity');
        $type = LeaveType::withoutGlobalScopes()->where('company_id', $c['e']->company_id)->whereIn('code', ['annual_leave', 'cp', 'paid_leave'])->value('id');
        $bal = collect(LeaveBalanceReadModel::forEmployee((int) $c['e']->company_id, (int) $c['e']->id, (int) substr($c['date'], 0, 4)))->firstWhere('leave_type_id', $type);
        $untaken = $bal ? (int) ($bal['usable'] ?? 0) : null; // hundredths of a day, same unit as the acquired right
        $acquired = $bal ? (int) ($bal['accrued'] ?? 0) : null;
        $carried = $bal ? (int) ($bal['carried_over'] ?? 0) : 0;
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
        $ref = $c['in']['leave_reference_gross'] ?? null;
        if (! $ref) {
            $missing[] = 'leave_reference_gross';
        }
        if ($carried > 0) {
            $missing[] = 'two_reference_periods'; // days from a previous period : its own gross pay — to instruct apart
        }
        if ($missing && ! ($rule['usable'] && $ref && $acquired)) {
            return self::item('paid_leave_indemnity', null, 'not_computable', $j, self::origin($rule, 'leave_ledger'), $missing);
        }
        $t = $rule['value']['tenth'];
        $tenth = intdiv((int) $ref['value'] * $t['numerator'] * $untaken, $t['denominator'] * max(1, $acquired));
        $j += ['reference_gross_cents' => (int) $ref['value'], 'reference_input' => self::trace($ref), 'tenth_cents' => $tenth,
            'formula' => "{$ref['value']} × {$t['numerator']}/{$t['denominator']} × {$untaken}/{$acquired}"];
        $maintained = $c['in']['maintained_pay'] ?? null;
        if (! $maintained) {
            return self::item('paid_leave_indemnity', $tenth, 'to_check', $j, self::origin($rule, 'leave_ledger'), array_merge($missing, ['maintained_pay']));
        }
        $j += ['maintained_cents' => (int) $maintained['value'], 'maintained_input' => self::trace($maintained), 'retained' => $tenth >= (int) $maintained['value'] ? 'tenth' : 'maintained_pay'];

        return self::item('paid_leave_indemnity', max($tenth, (int) $maintained['value']), $missing ? 'to_check' : 'computed', $j, self::origin($rule, 'leave_ledger'), $missing);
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
        $base = $c['in']['total_gross_paid']['value'] ?? self::sumHistory($c['history'], $c['contract']->start_date?->toDateString(), $c['date']);
        $complete = isset($c['in']['total_gross_paid']) || self::covers($c['history'], $c['contract']->start_date?->toDateString(), $c['date']);
        if (! $complete) {
            return self::item('end_of_fixed_term_indemnity', null, 'not_computable', $j + ['history_months' => count($c['history'])], self::origin($rule, 'payroll_lines'), ['total_gross_paid']);
        }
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
        $months = self::months($hire, CarbonImmutable::parse($end)->addDay()->toDateString());
        $eligible = self::months($hire, $notified);
        $missing = [];
        if (self::suspensions($c['e'], $hire, $end)) {
            $missing[] = 'suspension_periods'; // L1234-11 : suspensions do not count for the eligibility duration — to confirm
        }
        $j += ['hire_date' => $hire, 'seniority_end' => $end, 'seniority_months' => $months, 'eligibility_months' => $eligible];
        $min = (int) $legal['value']['min_seniority_months'];
        if ($eligible < $min) {
            return self::item('dismissal_indemnity', 0, $missing ? 'to_check' : 'not_due', $j + ['reason' => 'seniority_below_minimum', 'minimum_months' => $min], self::origin($legal, 'contract'), $missing);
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

    // ── notice indemnity (L1234-5) : due when the employer waived the notice ; whole months only (a partial month needs a method) ──
    private static function notice(array $c): array
    {
        $rule = CountingRules::read($c['company'], $c['contract'], $c['date'], 'notice_indemnity');
        $decision = $c['dep']['notice_decision'] ?? null;
        $requiredEnd = $c['dep']['notice']['required_end'] ?? null;
        $j = ['rule' => self::ruleRef($rule), 'decision' => $decision, 'notice_end' => $requiredEnd, 'last_day' => $c['date']];
        if (! $requiredEnd || $requiredEnd <= $c['date'] || $decision === null) {
            return self::item('notice_indemnity', 0, 'not_due', $j + ['reason' => 'notice_worked'], self::origin($rule, 'departure'), []); // the notice is worked : nothing to compensate
        }
        if ($decision === 'gross_misconduct') {
            return self::item('notice_indemnity', 0, 'not_due', $j + ['reason' => 'gross_misconduct'], self::origin($rule, 'departure'), []);
        }
        if ($decision === 'agreed_by_both') {
            return self::item('notice_indemnity', null, 'to_check', $j, self::origin($rule, 'departure'), ['notice_requester']); // at whose request : to confirm
        }
        if (! $rule['usable']) {
            return self::item('notice_indemnity', null, 'not_computable', $j, self::origin($rule, 'departure'), ['rule:notice_indemnity']);
        }
        $pay = $c['contract']?->currentCompensation;
        $from = CarbonImmutable::parse($c['date'])->addDay();
        $to = CarbonImmutable::parse($requiredEnd)->addDay();
        $wholeMonths = $from->day === $to->day ? $from->diffInMonths($to) : null;
        if (! $pay || ($pay->compensation_type ?? 'monthly') !== 'monthly' || ! $pay->base_salary_cents || $wholeMonths === null) {
            return self::item('notice_indemnity', null, 'not_computable', $j, self::origin($rule, 'pay_plan'), [! $pay || ! $pay->base_salary_cents ? 'pay_basis' : 'notice_proration_method']);
        }
        $amount = (int) $pay->base_salary_cents * (int) $wholeMonths;
        $j += ['monthly_cents' => (int) $pay->base_salary_cents, 'months' => (int) $wholeMonths, 'formula' => "{$pay->base_salary_cents} × {$wholeMonths}"];

        // « avantages … indemnité de congés payés comprise » : the leave acquired during the notice is to add (to check)
        return self::item('notice_indemnity', $amount, 'to_check', $j, self::origin($rule, 'pay_plan'), ['leave_on_notice']);
    }

    // ── helpers ──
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

    private static function sumHistory(array $h, ?string $from, string $to): int
    {
        return array_sum(array_map(fn ($r) => $r['period'][1] >= (string) $from ? $r['gross_cents'] : 0, $h));
    }

    private static function covers(array $h, ?string $from, string $to): bool
    {
        return $from !== null && count($h) > 0 && min(array_map(fn ($r) => $r['period'][0], $h)) <= $from && self::months($from, $to) <= count($h);
    }

    private static function months(?string $from, ?string $to): int
    {
        return $from && $to && $to > $from ? (int) CarbonImmutable::parse($from)->diffInMonths(CarbonImmutable::parse($to)) : 0;
    }

    private static function suspensions(Employee $e, ?string $from, string $to): bool
    {
        return \App\Core\Workforce\LeaveRequest::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereIn('status', ['approved', 'consumed'])->whereDate('date_from', '<=', $to)->whereDate('date_to', '>=', (string) $from)
            ->whereHas('leaveType', fn ($q) => $q->where('is_paid', false)->orWhereIn('code', ['sick_leave', 'maternity', 'paternity']))->exists();
    }

    private static function contract(Employee $e): ?EmploymentContract
    {
        return EmploymentContract::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
            ->whereIn('status', [EmploymentContract::STATUS_ACTIVE, EmploymentContract::STATUS_SUSPENDED, EmploymentContract::STATUS_TERMINATED])
            ->orderByDesc('start_date')->first();
    }

    private static function ruleRef(array $r): array
    {
        return ['status' => $r['status'], 'layer' => $r['layer'], 'reference' => $r['reference'], 'effective_from' => $r['effective_from'] ?? null];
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
