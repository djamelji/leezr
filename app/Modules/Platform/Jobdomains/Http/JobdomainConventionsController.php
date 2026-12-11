<?php

namespace App\Modules\Platform\Jobdomains\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Models\Company;
use App\Core\Workforce\Establishment;
use App\Core\Presets\JobdomainPresetLink;
use App\Core\Presets\PresetService;
use App\Core\Workforce\ConventionCollective;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Conventions\ActivityCorrespondenceBuilder;
use App\Modules\Workforce\Conventions\ConventionDiscovery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ADR-918 (O7) — the conventions side of ONE JobDomain, configured in the JobDomain and nowhere else :
 *  - its activity codes per market (data the discovery reads) ;
 *  - the conventions discovered for it from the SHARED legal referential (evidence and legal coverage are read, never copied) ;
 *  - its CONDITIONAL preset recommendations (convention, territory, categories, dates — ADR-915), next to the unconditional ones.
 * Refreshing the correspondence calls the official directory synchronously (operator action, never a scheduler).
 */
class JobdomainConventionsController extends Controller
{
    public function show(int $id, ConventionDiscovery $discovery): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $markets = array_unique(array_merge(array_keys((array) ($jd->activity_codes ?? [])), collect($jd->convention_refs ?? [])->pluck('market_key')->all(), ['FR']));
        $byMarket = collect($markets)->mapWithKeys(fn ($m) => [$m => collect($discovery->forJobdomain($jd, $m))->map(fn ($c) => array_intersect_key($c,
            array_flip(['id', 'idcc', 'name', 'active', 'origins', 'matched_codes', 'observed', 'legal_status', 'rules_validated', 'rules_to_review', 'source_url'])))->values()]);
        // ADR-919 — the conventions this trade works with : discovered for it, or chosen by its companies / their establishments
        $companyIds = Company::query()->where('jobdomain_key', $jd->key)->pluck('id');
        $used = Company::query()->whereIn('id', $companyIds)->whereNotNull('default_convention_collective_id')->pluck('default_convention_collective_id')
            ->merge(Establishment::withoutGlobalScopes()->whereIn('company_id', $companyIds)->whereNotNull('convention_collective_id')->pluck('convention_collective_id'));
        $relevant = $byMarket->flatten(1)->pluck('id')->merge($used)->map(fn ($v) => (int) $v)
            ->filter(fn ($id) => \App\Modules\Workforce\Conventions\Sources\ConventionIdcc::isConvention(ConventionCollective::find($id)?->idcc))->unique()->values();

        return response()->json([
            'jobdomain' => ['id' => $jd->id, 'key' => $jd->key, 'label' => $jd->label],
            'activity_codes' => (object) ($jd->activity_codes ?? []),
            'markets' => $byMarket->all(),
            'relevant_ids' => $relevant->all(),
            'conditional_links' => JobdomainPresetLink::query()->where('jobdomain_key', $jd->key)->where('condition_key', '!=', '')->orderBy('kind')->get()
                ->map(fn ($l) => ['id' => $l->id, 'kind' => $l->kind, 'family_key' => $l->family_key, 'market_key' => $l->market_key, 'convention_collective_id' => $l->convention_collective_id,
                    'convention' => $l->convention_collective_id ? ConventionCollective::find($l->convention_collective_id)?->short_name : null, 'subdivision_key' => $l->subdivision_key,
                    'categories' => $l->categories, 'effective_from' => $l->effective_from?->toDateString(), 'effective_until' => $l->effective_until?->toDateString(), 'pinned_version' => $l->pinned_version]),
            'registry_enabled' => (bool) config('conventions.registry.enabled'),
        ]);
    }

    public function updateCodes(Request $request, int $id): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $data = $request->validate(['activity_codes' => ['present', 'array'], 'activity_codes.*' => ['array', 'max:40'], 'activity_codes.*.*' => ['string', 'regex:/^\d{2}\.?\d{2}[A-Z]$/i']]);
        foreach (array_keys($data['activity_codes']) as $m) {
            abort_unless(\App\Core\Markets\Market::query()->where('key', $m)->exists(), 422, 'Unknown market '.$m);
        }
        $before = $jd->activity_codes;
        $jd->update(['activity_codes' => collect($data['activity_codes'])->map(fn ($codes) => array_values(array_unique(array_map('strtoupper', $codes))))->all()]);
        app(AuditLogger::class)->logPlatform('jobdomain.activity_codes_updated', 'jobdomain', $jd->key, ['diffBefore' => ['activity_codes' => $before], 'diffAfter' => ['activity_codes' => $jd->activity_codes]]);

        return response()->json(['activity_codes' => $jd->activity_codes]);
    }

    public function refresh(Request $request, int $id, ActivityCorrespondenceBuilder $builder): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $market = (string) $request->validate(['market_key' => ['required', 'string', 'exists:markets,key']])['market_key'];
        abort_unless(config('conventions.registry.enabled'), 409, __('conventions.platform.registry_disabled'));
        if (! app()->runningInConsole()) { // a web request limit : in the console (workers, tests) it would arm a deadline for the WHOLE process
            @set_time_limit(180);
        }
        $out = $builder->build($jd, $market, (int) config('conventions.correspondence.pages', 4), (float) config('conventions.correspondence.min_share', 0.1), (int) config('conventions.correspondence.min_sample', 20));
        app(AuditLogger::class)->logPlatform('jobdomain.conventions_refreshed', 'jobdomain', $jd->key, ['metadata' => ['market' => $market, 'run' => $out['run'], 'status' => $out['status']]]);

        return response()->json($out);
    }

    /**
     * ADR-938 — retain or exclude a convention for an activity of the trade (or the whole trade), ALWAYS justified, with
     * optional relevance conditions. The official evidence seen now is kept : the decision is flagged « to review » when
     * the official scope changes. Never a legal ruling : companies still confirm their convention.
     */
    public function saveAssociation(Request $request, int $id, \App\Modules\Workforce\Conventions\ConventionCandidates $engine): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $d = $request->validate(['market_key' => ['required', 'string', 'exists:markets,key'], 'activity_code' => ['nullable', 'string', 'regex:/^\d{2}\.?\d{2}[A-Z]$/i'],
            'convention_collective_id' => ['required', 'integer', 'exists:convention_collectives,id'], 'decision' => ['required', Rule::in(\App\Modules\Workforce\Conventions\JobdomainConventionAssociation::DECISIONS)],
            'justification' => ['required', 'string', 'min:10', 'max:1000'], 'conditions' => ['nullable', 'array'],
            'conditions.*' => ['nullable', 'string', 'max:200']]);
        $cc = ConventionCollective::findOrFail($d['convention_collective_id']);
        abort_unless($cc->market_key === $d['market_key'] && \App\Modules\Workforce\Conventions\Sources\ConventionIdcc::isConvention((string) $cc->idcc), 422, __('conventions.platform.convention_other_market'));
        $conditions = collect($d['conditions'] ?? [])->only(\App\Modules\Workforce\Conventions\JobdomainConventionAssociation::CONDITION_KEYS)->filter(fn ($v) => trim((string) $v) !== '')->all();
        $code = isset($d['activity_code']) ? (\App\Modules\Workforce\Conventions\ConventionDiscovery::codes([$d['activity_code']])[0] ?? '') : '';
        $codeLabel = $code === '' ? '' : substr($code, 0, 2).'.'.substr($code, 2);
        $official = $code === '' ? null : $engine->official($cc, $code);
        $a = \App\Modules\Workforce\Conventions\JobdomainConventionAssociation::updateOrCreate(
            ['jobdomain_key' => $jd->key, 'market_key' => $d['market_key'], 'activity_code' => $codeLabel, 'convention_collective_id' => $cc->id],
            ['decision' => $d['decision'], 'justification' => trim($d['justification']), 'conditions' => $conditions ?: null, 'decided_by' => $request->user('platform')?->id,
                'evidence_snapshot' => ['fingerprint' => \App\Modules\Workforce\Conventions\ConventionCandidates::fingerprint($official), 'official' => $official ? array_intersect_key($official, array_flip(['mention', 'article', 'partial', 'conditional'])) : null, 'at' => now()->toIso8601String()]]);
        app(AuditLogger::class)->logPlatform('jobdomain.convention_association_saved', 'jobdomain', $jd->key, ['metadata' => ['association' => $a->id, 'idcc' => $cc->idcc, 'code' => $codeLabel ?: '*', 'decision' => $a->decision]]);

        return response()->json(['id' => $a->id, 'decision' => $a->decision], 201);
    }

    /** ADR-938 — withdraw a Platform decision : the convention goes back to its automatic evidence. */
    public function deleteAssociation(int $id, int $associationId): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $a = \App\Modules\Workforce\Conventions\JobdomainConventionAssociation::query()->where('jobdomain_key', $jd->key)->findOrFail($associationId);
        $a->delete();
        app(AuditLogger::class)->logPlatform('jobdomain.convention_association_removed', 'jobdomain', $jd->key, ['metadata' => ['association' => $associationId]]);

        return response()->json(['removed' => $associationId]);
    }

    public function addLink(Request $request, int $id): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $d = $request->validate(['kind' => ['required', Rule::in(PresetService::KINDS)], 'family_key' => ['required', 'string', 'max:80'], 'market_key' => ['nullable', 'string', 'exists:markets,key'],
            'convention_collective_id' => ['nullable', 'integer', 'exists:convention_collectives,id'], 'subdivision_key' => ['nullable', 'string', 'max:40'],
            'categories' => ['nullable', 'array'], 'categories.*' => ['string', 'max:60'], 'effective_from' => ['nullable', 'date'], 'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'pinned_version' => ['nullable', 'integer', 'min:1']]);
        abort_if(empty($d['convention_collective_id']) && empty($d['subdivision_key']) && empty($d['categories']) && empty($d['effective_from']), 422, __('conventions.platform.link_needs_condition'));
        abort_unless(PresetService::familyVersions($d['kind'], $d['family_key'])->contains(fn ($v) => $v->published_at !== null), 422, __('conventions.platform.family_unpublished'));
        $link = JobdomainPresetLink::create(['jobdomain_key' => $jd->key] + $d);
        app(AuditLogger::class)->logPlatform('jobdomain.conditional_preset_added', 'jobdomain', $jd->key, ['metadata' => ['link' => $link->id, 'family' => $link->family_key, 'condition' => $link->condition_key]]);

        return response()->json(['id' => $link->id], 201);
    }

    public function removeLink(int $id, int $linkId): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $link = JobdomainPresetLink::query()->where('jobdomain_key', $jd->key)->where('condition_key', '!=', '')->findOrFail($linkId);
        $link->delete();
        app(AuditLogger::class)->logPlatform('jobdomain.conditional_preset_removed', 'jobdomain', $jd->key, ['metadata' => ['link' => $linkId, 'family' => $link->family_key]]);

        return response()->json(['removed' => $linkId]);
    }

    /** ADR-919 — JobDomain › Démarrage : what a new company of this trade receives (same engine as signup, with its presets) */
    public function startPreview(Request $request, int $id, \App\Modules\Workforce\Conventions\Registration\RegistrationPreview $preview): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $d = $request->validate(['market_key' => ['required', 'string', 'exists:markets,key'], 'plan_key' => ['nullable', 'string', 'max:50'],
            'convention_collective_id' => ['nullable', 'integer', 'exists:convention_collectives,id'], 'convention_scope' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/']]);

        return response()->json($preview->preview($jd->key, $d['market_key'], $d['plan_key'] ?? 'starter', $d['convention_collective_id'] ?? null, $d['convention_scope'] ?? null, true));
    }
}
