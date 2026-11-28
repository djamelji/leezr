<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainComposition;
use App\Core\Models\Company;
use App\Core\Policies\CompanyPolicy;
use App\Core\Presets\JobdomainPresetLink;
use App\Core\Presets\PresetService;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\Establishment;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use App\Modules\Workforce\Conventions\Sources\ConventionIdcc;

/**
 * ADR-921 — what the Platform needs to see of a trade that maintains itself : readiness, what was discovered and prepared,
 * what applies, what updates by itself, what companies customised, and ONLY the exceptions that need a person.
 * Pure read of the existing stores (conventions, rules, links, composition, impacts, runs) — nothing duplicated.
 */
final class JobdomainReadiness
{
    public function __construct(private readonly ConventionDiscovery $discovery) {}

    public function for(Jobdomain $jd, string $market = 'FR'): array
    {
        $companies = Company::query()->where('jobdomain_key', $jd->key)->get(['id', 'name', 'default_convention_collective_id', 'convention_confirmed_at']);
        $ids = $companies->pluck('id');
        $used = $companies->pluck('default_convention_collective_id')->filter()
            ->merge(Establishment::withoutGlobalScopes()->whereIn('company_id', $ids)->whereNotNull('convention_collective_id')->pluck('convention_collective_id'))
            ->map(fn ($v) => (int) $v)->unique();
        $found = collect($this->discovery->forJobdomain($jd, $market))->filter(fn ($c) => ConventionIdcc::isConvention((string) $c['idcc']))->keyBy('id');
        $conventionIds = $found->keys()->merge($used)->unique()->filter(fn ($id) => ConventionIdcc::isConvention(ConventionCollective::find($id)?->idcc));
        $conventions = $conventionIds->map(function ($id) use ($found, $companies) {
            $cc = ConventionCollective::find($id);
            $rules = ConventionCollectiveRule::where('convention_collective_id', $id)->get(); // isApplicable() reads the reviewed value too
            $validated = $rules->filter(fn ($r) => $r->isApplicable());

            return ['id' => $id, 'idcc' => $cc->idcc, 'name' => $cc->short_name, 'found' => $found->has($id), 'origins' => $found[$id]['origins'] ?? ['company'],
                'observed' => $found[$id]['observed'] ?? null, 'companies' => $companies->where('default_convention_collective_id', $id)->count(),
                'provisions' => $rules->count(), 'validated' => $validated->count(), 'to_review' => $rules->count() - $validated->count(),
                'functions' => $validated->where('rule_type', 'classification')->sum(fn ($r) => collect($r->value['levels'] ?? [])->sum(fn ($l) => count((array) ($l['jobs'] ?? [])))),
                'texts' => ConventionArticle::where('convention_collective_id', $id)->count(), 'snapshots' => ConventionPresetSnapshot::where('convention_collective_id', $id)->count()];
        })->values();

        $links = JobdomainPresetLink::query()->where('jobdomain_key', $jd->key)->get();
        $presets = $links->map(fn ($l) => ['kind' => $l->kind, 'family_key' => $l->family_key, 'conditional' => $l->condition_key !== '',
            'published' => PresetService::familyVersions($l->kind, $l->family_key)->contains(fn ($v) => $v->published_at !== null)])->values();
        $composition = JobdomainComposition::describe($jd);
        $impacts = ConventionChangeImpact::query()->whereIn('company_id', $ids)->get(['id', 'company_id', 'item', 'treatment', 'status', 'effective_from', 'detail']);
        $policies = collect(app(WorkforceRuleResolver::class)->policyMap())->filter()->unique()->values()->all();
        $customised = CompanyPolicy::withoutGlobalScopes()->whereIn('company_id', $ids)->domain(WorkforceRuleResolver::DOMAIN)->where('source', 'admin_manual')
            ->whereIn('policy_key', $policies)->whereNotNull('value')->activeAt(now())->get(['company_id', 'policy_key']);
        $watch = ConventionSyncRun::query()->where('source', 'watch')->where('market_key', $market)->latest('id')->first();
        $prep = JobdomainAutoPreparation::lastRun($jd);

        $exceptions = $this->exceptions($jd, $conventions, $presets, $impacts, $watch, $prep, $companies, $market);

        return [
            'jobdomain' => ['id' => $jd->id, 'key' => $jd->key, 'label' => $jd->label, 'is_active' => (bool) $jd->is_active, 'signup_available' => (bool) $jd->signup_available,
                'activity_codes' => (array) (($jd->activity_codes ?? [])[$market] ?? [])],
            'readiness' => $this->readiness($conventions, $presets, $composition, $exceptions),
            'preparation' => $prep ? ['id' => $prep->id, 'status' => $prep->status, 'at' => $prep->finished_at?->toIso8601String(), 'steps' => collect((array) $prep->stats)->except('jobdomain')->all()] : null,
            'automation' => ConventionAutomationStatus::for($market), // ADR-924 : the only source of an « automatic » label
            'watch' => $watch ? ['id' => $watch->id, 'status' => $watch->status, 'at' => ($watch->finished_at ?? $watch->started_at)?->toIso8601String(), 'error' => $watch->error] : null,
            'conventions' => $conventions->all(),
            'presets' => $presets->all(),
            'modules' => ['start' => collect($composition['modules'])->where('start', true)->pluck('key')->values()->all(),
                'recommended' => collect($composition['modules'])->where('recommended', true)->pluck('key')->values()->all(),
                'compatible' => collect($composition['modules'])->where('compatible', true)->count()],
            'companies' => ['total' => $companies->count(), 'with_convention' => $companies->whereNotNull('default_convention_collective_id')->count(),
                'confirmed' => $companies->whereNotNull('convention_confirmed_at')->count(), 'customising' => $customised->pluck('company_id')->unique()->count()],
            'updates' => [
                'applied' => $impacts->where('status', 'applied')->count(),
                'upcoming' => $impacts->where('treatment', 'automatic')->where('status', 'proposed')->count(),
                'customised_proposals' => $impacts->where('treatment', 'company_confirmation')->where('status', 'proposed')->count(),
                'incompatible' => $impacts->where('treatment', 'incompatible')->where('status', 'proposed')->count(),
                'awaiting_review' => $impacts->where('treatment', 'legal_review')->where('status', 'proposed')->count(),
                'customised_rules' => $customised->groupBy('policy_key')->map->count()->all(),
                'recent' => $impacts->where('status', 'applied')->sortByDesc('id')->take(5)->map(fn ($i) => ['company' => $companies->firstWhere('id', $i->company_id)?->name, 'item' => $i->item,
                    'effective_from' => $i->effective_from?->toDateString()])->values()->all(),
            ],
            'exceptions' => $exceptions,
        ];
    }

    private function exceptions(Jobdomain $jd, $conventions, $presets, $impacts, ?ConventionSyncRun $watch, ?ConventionSyncRun $prep, $companies, string $market = 'FR'): array
    {
        $out = [];
        $observed = $conventions->filter(fn ($c) => $c['found'] && $c['observed']);
        if ($conventions->where('found', true)->isEmpty()) {
            $out[] = ['kind' => 'no_convention', 'severity' => 'warning'];
        } elseif ($observed->count() > 1) {
            $shares = $observed->map(fn ($c) => collect($c['observed'])->max('share') ?? 0)->sortDesc()->values();
            if (($shares[1] ?? 0) >= 0.2) {
                $out[] = ['kind' => 'ambiguous_convention', 'severity' => 'warning', 'conventions' => $observed->pluck('name')->values()->all()];
            }
        }
        foreach ((array) ($prep?->stats ?? []) as $step => $s) {
            if (is_array($s) && in_array($s['status'] ?? null, ['unavailable', 'failed'], true)) {
                $out[] = ['kind' => 'source_unavailable', 'severity' => $s['status'] === 'failed' ? 'error' : 'warning', 'step' => $step, 'reason' => $s['reason'] ?? $s['error'] ?? null];
            }
        }
        // ADR-924 — the automation status decides : off / never run / stale = updates are NOT automatic (said) ; failing = error
        $auto = ConventionAutomationStatus::for($market);
        if (! $auto['automatic']) {
            $out[] = ['kind' => 'source_unavailable', 'severity' => $auto['state'] === 'failing' ? 'error' : 'warning', 'step' => 'watch',
                'reason' => $auto['state'] === 'failing' ? ($watch?->error ?: 'watch_failing') : 'watch_'.$auto['state']];
        }
        $toReview = $conventions->sum('to_review');
        if ($toReview > 0) {
            $out[] = ['kind' => 'pending_review', 'severity' => 'info', 'count' => $toReview, 'conventions' => $conventions->where('to_review', '>', 0)->pluck('name')->values()->all()];
        }
        $incompatible = $impacts->where('treatment', 'incompatible')->where('status', 'proposed');
        if ($incompatible->isNotEmpty()) {
            $out[] = ['kind' => 'incompatible_customisation', 'severity' => 'error', 'count' => $incompatible->count(),
                'companies' => $incompatible->pluck('company_id')->unique()->map(fn ($id) => $companies->firstWhere('id', $id)?->name)->filter()->values()->all()];
        }
        $missing = (array) ($prep?->stats['presets']['missing_families'] ?? []);
        $missing = array_values(array_diff($missing, $presets->where('conditional', false)->pluck('kind')->all()));
        if ($missing !== []) {
            $out[] = ['kind' => 'unresolved_preset', 'severity' => 'warning', 'family' => implode(', ', $missing), 'preset_kind' => 'missing'];
        }
        foreach ($presets->where('published', false) as $p) {
            $out[] = ['kind' => 'unresolved_preset', 'severity' => 'warning', 'family' => $p['family_key'], 'preset_kind' => $p['kind']];
        }

        return $out;
    }

    private function readiness($conventions, $presets, array $composition, array $exceptions): array
    {
        $checks = [
            'conventions' => $conventions->where('found', true)->isNotEmpty(),
            'validated' => $conventions->sum('validated') > 0,
            'modules' => collect($composition['modules'])->where('start', true)->isNotEmpty(),
            'presets' => $presets->where('conditional', false)->where('published', true)->isNotEmpty(),
        ];
        $blocking = collect($exceptions)->whereIn('severity', ['error'])->count();

        return ['checks' => $checks, 'score' => (int) round(100 * collect($checks)->filter()->count() / count($checks)),
            'state' => $blocking > 0 ? 'attention' : (collect($checks)->every(fn ($v) => $v) ? 'ready' : 'partial')];
    }
}
