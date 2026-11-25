<?php

namespace App\Modules\Platform\Workforce;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Markets\Market;
use App\Core\Markets\MarketRuleSet;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\TimePolicy;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Http\JsonResponse;

/**
 * ADR-897 (Lot 6) — Platform › Référentiels Workforce, READ ONLY (doc 24 §2) : what the code defines (contract
 * types, work models, time-tracking modes, reference leave types per Market) and the dated Market rules that bound
 * them, with their version in force. A dated change goes through Market › Règles (proposal → validation) ; the
 * code-defined lists change with a release. No Company data is read (no counter of employees or contracts).
 */
class WorkforceReferentialsController
{
    private const TIME_DOMAINS = ['workforce', 'workforce_time'];

    public function __invoke(): JsonResponse
    {
        $today = now()->toDateString();
        $markets = Market::query()->orderBy('key')->get(['key', 'name', 'is_active']);
        $rules = MarketRuleSet::query()->whereIn('domain', self::TIME_DOMAINS)->orderBy('market_key')->orderBy('rule_key')->orderByDesc('effective_from')->get()
            ->groupBy(fn ($r) => $r->market_key.'|'.$r->domain.'|'.$r->rule_key)
            ->map(function ($versions) use ($today) {
                $inForce = $versions->first(fn ($v) => $v->effective_from->toDateString() <= $today && (! $v->effective_until || $v->effective_until->toDateString() >= $today));
                $next = $versions->filter(fn ($v) => $v->effective_from->toDateString() > $today)->sortBy('effective_from')->first();
                $v0 = $versions->first();

                return ['market_key' => $v0->market_key, 'domain' => $v0->domain, 'rule_key' => $v0->rule_key,
                    'value' => $inForce?->value, 'since' => $inForce?->effective_from->toDateString(), 'source' => $inForce?->source, 'reference' => $inForce?->reference,
                    'scheduled' => $next ? ['value' => $next->value, 'from' => $next->effective_from->toDateString()] : null, 'versions' => $versions->count(),
                    // C1 (ADR-907) — legal review status and articulation of the version in force (null = historical behaviour)
                    'review_status' => $inForce?->effectiveReviewStatus(), 'articulation' => $inForce?->articulation];
            })->values();

        return response()->json([
            'contract_types' => EmploymentContract::CONTRACT_TYPES,
            'work_models' => EmploymentContract::WORK_MODELS,
            'time_modes' => TimePolicy::MODES,
            'rules' => $rules,
            'leave_types' => $markets->mapWithKeys(fn ($m) => [$m->key => [
                // CU (ADR-907) — a Market without its own reference list has NONE (no French fallback) — shown, never hidden
                'not_configured' => LeaveTypeSeeder::typesForMarket($m->key) === [],
                'types' => collect(LeaveTypeSeeder::typesForMarket($m->key))->map(fn ($t) => [
                    'code' => $t['code'], 'name' => $t['name'], 'description' => $t['description'] ?? null,
                    'annual_entitlement_hundredths' => $t['annual_entitlement_hundredths'] ?? null, 'accrual_mode' => $t['accrual_mode'] ?? null,
                    'carry_over_hundredths' => $t['carry_over_hundredths'] ?? null, 'carry_over_deadline_month' => $t['carry_over_deadline_month'] ?? null,
                    'is_paid' => $t['is_paid'] ?? null, 'requires_approval' => $t['requires_approval'] ?? null,
                ])->values(),
            ]]),
            // ADR-898 — a Market is « validated » for Workforce only with its own dated rules AND its own leave reference ;
            // an active Market without them (GB today : FR leave types reused, no working-time rule) is flagged, never hidden
            'markets' => $markets->map(fn ($m) => ['key' => $m->key, 'name' => $m->name, 'is_active' => (bool) $m->is_active,
                'time_rules' => $rules->where('market_key', $m->key)->count(),
                'workforce_validated' => \App\Core\Workforce\WorkforceMarketReadiness::ready($m->key)])->values(), // RC : the same rule as activation
            'jobdomains' => Jobdomain::query()->orderBy('key')->get(['key', 'label', 'default_modules'])->map(fn ($j) => ['key' => $j->key, 'label' => $j->label,
                'workforce_modules' => collect((array) $j->default_modules)->filter(fn ($k) => str_starts_with((string) $k, 'workforce'))->values()])->values(),
            // carry-over settings exist per leave type but NO process applies them (lot 5.1 §3) : stated, not hidden
            'carry_over_applied' => false,
        ]);
    }
}
