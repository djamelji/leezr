<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Models\Company;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\EmploymentContract;
use App\Modules\Workforce\Counting\CountingRules;
use Illuminate\Support\Carbon;

/**
 * ADR-922 — the COMPLIANCE CONFIGURATION a company of a trade receives (and a company has), as operational parameters :
 * each with its value, its source (law / convention / default), its status and the control of the software that really
 * uses it. Read from the existing engines (CompanyConfigurationResolver, CountingRules, ConventionalParameters) — the
 * same values the modules apply ; nothing copied, nothing invented. Status :
 *   applied      — a legally validated rule, used by the control named (ADR-924 : nothing else is « applied ») ;
 *   provided     — a validated rule shown / used as structure, but no control of the software checks it ;
 *   own          — the company's own setting ;
 *   software_default — a value of the software, NOT a legal rule (said as such) ;
 *   to_review    — the rule exists but is not legally validated : NOT used to guarantee compliance ;
 *   to_decide    — the rule is validated but cannot be turned into a parameter safely (said why) ;
 *   not_set      — nothing applicable for this population / sub-sector / date.
 */
final class ReferenceConfiguration
{
    private const CONTROLS = [
        'work_time' => ['planning', 'time'], 'breaks' => ['planning', 'time'], 'planning' => ['planning'], 'organization' => ['planning'],
    ];

    public function __construct(private readonly CompanyConfigurationResolver $resolver, private readonly ConventionalParameters $params) {}

    /** @param array{company?: ?Company, jobdomain_key?: string, market_key?: string, convention_id?: ?int, category?: ?string, scope?: ?string, date?: string} $ctx */
    public function build(array $ctx): array
    {
        $company = $ctx['company'] ?? null;
        $date = Carbon::parse($ctx['date'] ?? now())->toDateString();
        $resolveCtx = array_filter(['company' => $company, 'jobdomain_key' => $ctx['jobdomain_key'] ?? null, 'market_key' => $ctx['market_key'] ?? null, 'category' => $ctx['category'] ?? null,
            'establishment_id' => $ctx['establishment_id'] ?? null, 'date' => $date], fn ($v) => $v !== null)
            + (array_key_exists('convention_id', $ctx) ? ['convention_id' => $ctx['convention_id']] : []) + (array_key_exists('scope', $ctx) ? ['scope' => $ctx['scope']] : []);
        $r = $this->resolver->resolve($resolveCtx);
        $convId = $r['context']['convention_id'] ?? null;
        $probe = $company ?? new Company(['jobdomain_key' => $ctx['jobdomain_key'] ?? null, 'market_key' => $ctx['market_key'] ?? 'FR']);
        if (! $company) {
            $probe->forceFill(['default_convention_collective_id' => $convId, 'convention_scope' => $ctx['scope'] ?? null]);
        }
        $cat = ! empty($ctx['category']) ? ConventionCategory::usable((string) $probe->market_key, $convId ? (int) $convId : null)->firstWhere('key', mb_strtolower((string) $ctx['category'])) : null;
        $contract = (new EmploymentContract)->forceFill(['company_id' => $company?->id, 'convention_collective_id' => $convId, 'category_ref_id' => $cat?->id, 'work_model_key' => 'horaire', 'time_basis' => 'full_time',
            'establishment_id' => $r['context']['establishment_id'] ?? null]);

        $groups = [];
        foreach (['work_time', 'breaks', 'planning', 'organization'] as $section) {
            foreach ($r[$section] ?? [] as $key => $p) {
                if ($p['value'] === null && $p['status'] === 'to_complete') {
                    continue;
                }
                // ADR-924 — « applied » = a LEGALLY VALIDATED rule (validated law, or a validated convention provision — the
                // resolver keeps no other) used by the control named ; a software default is never presented as a rule
                $validated = $p['source'] === 'convention' || ($p['source'] === 'market_law' && $p['review_status'] === 'validated');
                $status = match (true) {
                    $p['blocked'] !== [] => 'to_review',
                    $p['source'] === 'default' => 'software_default',
                    $p['source'] === 'company' => 'own',
                    $validated => 'applied',
                    default => 'to_review',
                };
                $groups['working_time'][] = ['key' => $key, 'value' => $p['value'], 'source' => $this->source($p['source']), 'status' => $status,
                    'controls' => self::CONTROLS[$section], 'reference' => $p['reference'], 'effective_from' => $p['effective_from'], 'pending' => (bool) $p['pending']];
            }
        }
        // overtime : the counting engine's own reader (convention premiums translated into the scale)
        $scale = CountingRules::read($probe, $contract, $date, 'overtime_scale');
        $groups['overtime'][] = ['key' => 'overtime_scale', 'value' => collect((array) ($scale['value']['tranches'] ?? []))->map(fn ($t) => ['from_hours' => $t['from_hours'], 'to_hours' => $t['to_hours'] ?? null, 'rate_percent' => ($t['rate_bps'] ?? 0) / 100])->all(),
            'source' => $scale['layer'] === 'convention' ? 'convention' : ($scale['layer'] === 'market' ? 'law' : null),
            'status' => $scale['usable'] ? 'applied' : (($scale['status'] !== 'missing' || $this->params->provision($probe, $contract, $date, 'overtime_premium', 'workforce_payroll')['status'] === 'to_review') ? 'to_review' : 'not_set'),
            'controls' => ['payroll'], 'reference' => $scale['reference'], 'effective_from' => $scale['effective_from']];

        // ADR-925 — the rest of the legal referential (France : labour code), read through the counting reader (an applicable
        // convention provision first, then the Market) : complementary hours, quota, compensatory rest, night, Sunday,
        // public holidays, part time, forfait. « applied » only where a control uses it ; otherwise « provided ».
        foreach (self::LAW_ROWS as [$group, $key, $controls]) {
            $row = $this->lawRow($probe, $contract, $date, $key, $controls);
            if ($row !== null) {
                $groups[$group][] = $row;
            }
        }

        // contracts : trial period (prepared + controlled), notice (reference)
        $trial = $this->params->trialPeriod($probe, $contract, $date);
        $groups['contracts'][] = ['key' => 'trial_period', 'value' => $trial['max'] ? ['max' => $trial['max'], 'prepared' => (bool) $trial['default']] : null, 'source' => 'convention',
            'status' => $this->status($trial['status']), 'controls' => ['contract'], 'reference' => $trial['reference']];
        foreach (['dismissal', 'resignation'] as $kind) {
            $n = $this->params->notice($probe, $contract, $kind, 12, $date);
            // ADR-924 : the notice is PROVIDED (shown at the end of a collaboration), no control uses it → never « applied »
            $groups['contracts'][] = ['key' => 'notice_'.$kind, 'value' => $n['duration'], 'source' => 'convention', 'status' => $this->status($n['status'], false), 'controls' => [], 'reference' => $n['reference'],
                'note' => 'seniority_12_months'];
        }

        // leave : paid leave (unit to decide when the convention counts in another unit), family events (controlled)
        // ADR-926 — paid leave from its ONE reader (one vocabulary : ouvrables / ouvrés, equivalence by the organisation) ;
        // « applied » once the company's paid-leave type follows it (its basis chosen), « to decide » until then
        $pl = \App\Modules\Workforce\Leave\PaidLeaveRules::rule($probe, $contract, $date);
        $plType = $company ? \App\Core\Workforce\LeaveType::withoutGlobalScopes()->where('company_id', $company->id)->where(fn ($q) => $q->where('category', 'paid_leave')->orWhere('code', 'annual_leave'))
            ->whereNull('archived_at')->orderBy('id')->get()->first(fn ($t) => \App\Modules\Workforce\Leave\PaidLeaveRules::setup($t) !== null) : null;
        $wd = \App\Modules\Workforce\Leave\PaidLeaveRules::workDays($probe, $contract);
        $groups['leave'][] = ['key' => 'annual_leave', 'value' => $pl['usable'] ? ['annual_days' => $pl['annual_days'], 'basis' => $pl['basis'],
            'equivalent' => ['ouvrables' => round(\App\Modules\Workforce\Leave\PaidLeaveRules::toBasis($pl['annual_days'], $pl['basis'], 'ouvrables', $wd), 2),
                'ouvres' => round(\App\Modules\Workforce\Leave\PaidLeaveRules::toBasis($pl['annual_days'], $pl['basis'], 'ouvres', $wd), 2)], 'work_days' => $wd,
            'company_basis' => $plType ? \App\Modules\Workforce\Leave\PaidLeaveRules::setup($plType)['basis'] : null] : null,
            'source' => $pl['layer'] === 'convention' ? 'convention' : 'law',
            'status' => ! $pl['usable'] ? 'to_review' : ($plType ? 'applied' : ($company ? 'to_decide' : 'provided')), 'controls' => $plType ? ['leave_accrual', 'leave_request'] : [],
            'reference' => $pl['reference'], 'why' => ! $pl['usable'] ? null : ($plType ? null : 'choose_basis')];
        $events = $this->params->provision($probe, $contract, $date, 'exceptional_leave');
        foreach (collect((array) ($events['rule']?->value['events'] ?? []))->unique('event') as $e) {
            $groups['leave'][] = ['key' => 'event:'.$e['event'], 'label' => $e['label'], 'value' => ['days' => $e['days'], 'min_seniority_months' => $e['min_seniority_months'] ?? 0],
                'source' => 'convention', 'status' => $this->status($events['status']), 'controls' => ['leave_request'], 'reference' => $events['reference']];
        }

        // pay : minimum wage by coefficient (controlled at contract creation)
        $wages = collect($r['provisions']['payroll'] ?? [])->filter(fn ($p) => str_starts_with($p['rule_key'], 'salary_minimum'));
        $groups['pay'][] = ['key' => 'minimum_wage', 'value' => ['tables' => $wages->count(), 'validated' => $wages->filter(fn ($p) => str_starts_with($p['status'], 'applicable'))->count()],
            'source' => 'convention', 'status' => $wages->contains(fn ($p) => str_starts_with($p['status'], 'applicable')) ? 'applied' : ($wages->isEmpty() ? 'not_set' : 'to_review'), 'controls' => ['contract']];

        // classification : functions of the validated classification (created at signup, inherited)
        $groups['classification'][] = ['key' => 'functions', 'value' => ['count' => count($r['convention_functions'] ?? [])], 'source' => 'convention',
            'status' => ($r['convention_functions'] ?? []) !== [] ? 'provided' : 'to_review', 'controls' => []]; // ADR-924 : structure, no control

        $all = collect($groups)->flatten(1);

        return ['context' => $r['context'] + ['convention' => $r['convention'], 'categories' => $r['classifications'], 'scopes' => collect($r['scopes'] ?? [])->where('validated', true)->values()->all()],
            'summary' => ['applied' => $all->where('status', 'applied')->count(), 'to_review' => $all->where('status', 'to_review')->count(), 'to_decide' => $all->where('status', 'to_decide')->count(),
                'software_default' => $all->where('status', 'software_default')->count(), 'own' => $all->where('status', 'own')->count(), 'provided' => $all->where('status', 'provided')->count(),
                'guaranteed' => $all->whereIn('status', ['to_review', 'to_decide'])->isEmpty()],
            'groups' => $groups];
    }

    /** [group, rule key, controls that use it] */
    private const LAW_ROWS = [
        ['overtime', 'complementary_hours_scale', ['payroll']], ['overtime', 'complementary_hours_max_percent', []], ['overtime', 'overtime_annual_quota', []],
        ['overtime', 'overtime_compensatory_rest', []],
        ['night', 'night_work_premium', ['payroll']], ['night', 'night_worker_threshold', []], ['night', 'night_daily_hours_max', []], ['night', 'night_weekly_hours_avg_max', []],
        ['sunday_holiday', 'sunday_rest', []], ['sunday_holiday', 'sunday_work_premium', ['payroll']], ['sunday_holiday', 'holiday_may_first_off', []], ['sunday_holiday', 'holiday_work_premium', ['payroll']],
        ['contracts', 'part_time_min_weekly_hours', []], ['contracts', 'forfait_days_max', []],
    ];

    private function lawRow(Company $probe, EmploymentContract $contract, string $date, string $key, array $controls): ?array
    {
        $r = CountingRules::read($probe, $contract, $date, $key);
        if ($r['status'] === 'missing') {
            return null;
        }
        $value = $r['value'] === null ? null : collect((array) $r['value'])->except('_legal')->all();
        $premium = str_ends_with($key, '_premium');
        // the law gives no premium but the applicable convention may : unknown (never shown as « none »)
        $conventionMayProvide = $premium && $r['usable'] && $r['layer'] === 'market' && ($value['applicable'] ?? true) === false
            && (\App\Core\Workforce\Conventions\ApplicableConvention::resolve($probe, $contract)['id'] ?? null);
        $status = match (true) {
            ! $r['usable'] => 'to_review',
            (bool) $conventionMayProvide => 'to_review',
            $controls !== [] => 'applied',
            default => 'provided',
        };

        return ['key' => $key, 'value' => $value, 'source' => $r['layer'] === 'convention' ? 'convention' : 'law', 'status' => $status, 'controls' => $controls,
            'reference' => $r['reference'], 'effective_from' => $r['effective_from'], 'why' => $conventionMayProvide ? 'convention_provision_unknown' : ($r['usable'] ? null : $r['status'])];
    }

    private function source(string $s): string
    {
        return match ($s) { 'market_law' => 'law', 'convention' => 'convention', 'company' => 'own', default => 'default' };
    }

    /** A validated provision is « applied » only when a control of the software uses it ; otherwise it is « provided ». */
    private function status(string $s, bool $controlled = true): string
    {
        return match (true) { $s === 'applicable' => $controlled ? 'applied' : 'provided', $s === 'to_review' => 'to_review', default => 'not_set' };
    }
}
