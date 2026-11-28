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
 *   applied      — a validated rule, used by the control named ;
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
                $verified = $p['source'] === 'convention' || ($p['source'] === 'market_law' && $p['review_status'] === 'validated') || in_array($p['source'], ['company', 'default'], true);
                $groups['working_time'][] = ['key' => $key, 'value' => $p['value'], 'source' => $this->source($p['source']), 'status' => $p['blocked'] !== [] || ! $verified ? 'to_review' : 'applied',
                    'controls' => self::CONTROLS[$section], 'reference' => $p['reference'], 'effective_from' => $p['effective_from'], 'pending' => (bool) $p['pending']];
            }
        }
        // overtime : the counting engine's own reader (convention premiums translated into the scale)
        $scale = CountingRules::read($probe, $contract, $date, 'overtime_scale');
        $groups['overtime'][] = ['key' => 'overtime_scale', 'value' => collect((array) ($scale['value']['tranches'] ?? []))->map(fn ($t) => ['from_hours' => $t['from_hours'], 'to_hours' => $t['to_hours'] ?? null, 'rate_percent' => ($t['rate_bps'] ?? 0) / 100])->all(),
            'source' => $scale['layer'] === 'convention' ? 'convention' : ($scale['layer'] === 'market' ? 'law' : null),
            'status' => $scale['usable'] ? 'applied' : (($scale['status'] !== 'missing' || $this->params->provision($probe, $contract, $date, 'overtime_premium', 'workforce_payroll')['status'] === 'to_review') ? 'to_review' : 'not_set'),
            'controls' => ['payroll'], 'reference' => $scale['reference'], 'effective_from' => $scale['effective_from']];

        // contracts : trial period (prepared + controlled), notice (reference)
        $trial = $this->params->trialPeriod($probe, $contract, $date);
        $groups['contracts'][] = ['key' => 'trial_period', 'value' => $trial['max'] ? ['max' => $trial['max'], 'prepared' => (bool) $trial['default']] : null, 'source' => 'convention',
            'status' => $this->status($trial['status']), 'controls' => ['contract'], 'reference' => $trial['reference']];
        foreach (['dismissal', 'resignation'] as $kind) {
            $n = $this->params->notice($probe, $contract, $kind, 12, $date);
            $groups['contracts'][] = ['key' => 'notice_'.$kind, 'value' => $n['duration'], 'source' => 'convention', 'status' => $this->status($n['status']), 'controls' => ['end_of_contract_info'], 'reference' => $n['reference'],
                'note' => 'seniority_12_months'];
        }

        // leave : paid leave (unit to decide when the convention counts in another unit), family events (controlled)
        $annual = $this->params->provision($probe, $contract, $date, 'annual_leave');
        $groups['leave'][] = ['key' => 'annual_leave', 'value' => $annual['rule']?->value, 'source' => 'convention',
            'status' => $annual['status'] === 'applicable' ? 'to_decide' : $this->status($annual['status']), 'controls' => ['leave_accrual'], 'reference' => $annual['reference'], 'why' => $annual['status'] === 'applicable' ? 'unit_basis' : null];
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
            'status' => ($r['convention_functions'] ?? []) !== [] ? 'applied' : 'to_review', 'controls' => ['organisation']];

        $all = collect($groups)->flatten(1);

        return ['context' => $r['context'] + ['convention' => $r['convention'], 'categories' => $r['classifications'], 'scopes' => collect($r['scopes'] ?? [])->where('validated', true)->values()->all()],
            'summary' => ['applied' => $all->where('status', 'applied')->count(), 'to_review' => $all->where('status', 'to_review')->count(), 'to_decide' => $all->where('status', 'to_decide')->count(),
                'guaranteed' => $all->whereIn('status', ['to_review', 'to_decide'])->isEmpty()],
            'groups' => $groups];
    }

    private function source(string $s): string
    {
        return match ($s) { 'market_law' => 'law', 'convention' => 'convention', 'company' => 'own', default => 'default' };
    }

    private function status(string $s): string
    {
        return match (true) { $s === 'applicable' => 'applied', $s === 'to_review' => 'to_review', default => 'not_set' };
    }
}
