<?php

namespace App\Modules\Workforce\Conventions\Registration;

use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\DocumentType;
use App\Core\Fields\FieldDefinition;
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Modules\Workforce\Conventions\CompanyConfigurationResolver;
use App\Modules\Workforce\Conventions\CompanyConventionEvidence;
use App\Modules\Workforce\Conventions\ConventionDiscovery;
use App\Modules\Workforce\Conventions\ConventionPresetApplier;
use App\Modules\Workforce\Conventions\Sources\CompanyRegistry;

/**
 * ADR-918 (O1, O2, O4) — what the public signup shows BEFORE anything exists. Pure read : no company, no write.
 *  - lookup  : the company's public identity and declared conventions (official directory, cached), then the candidate
 *              conventions with plain explanations and what still needs a confirmation ;
 *  - preview : what the new company will receive (the single resolver of ADR-915 and the applier of ADR-918 on a
 *              prospective company) — modules split « included » / « optional, paid » (never ticked), functions, absence
 *              types, documents, contracts, working-time highlights, and what stays « to verify ».
 * Company vocabulary only.
 */
final class RegistrationPreview
{
    public function __construct(private readonly ConventionDiscovery $discovery, private readonly CompanyConfigurationResolver $resolver,
        private readonly ConventionPresetApplier $applier, private readonly CompanyRegistry $registry) {}

    public function lookup(string $jobdomain, string $market, ?string $siret, ?string $activityCode): array
    {
        $found = $siret ? CompanyConventionEvidence::lookup($this->registry, $siret) : null;
        $prospect = new Company(['jobdomain_key' => $jobdomain, 'market_key' => $market, 'naf_code' => $found['activity_code'] ?? $activityCode]);
        $d = $this->discovery->forCompany($prospect, null, ['declared' => $found['declared'] ?? [], 'head_office' => $found['head_office_declared'] ?? []]);
        $candidates = array_map(fn ($c) => array_intersect_key($c, array_flip(['id', 'idcc', 'name', 'match', 'explanation', 'legal_status'])), $d['candidates']);

        return [
            'registry' => $siret === null ? 'not_asked' : ($found === null ? (config('conventions.registry.enabled') ? 'not_found' : 'unavailable') : 'found'),
            'identity' => $found['identity'] ?? null,
            'activity_code' => $d['activity_code'],
            'candidates' => $candidates,
            'suggested' => $d['single_match'],
            // a separate convention step is needed only when Leezr cannot propose ONE convention
            'needs_choice' => $candidates !== [] && $d['single_match'] === null,
            'establishments' => collect($d['establishment_conventions'])->map(fn ($id) => collect($candidates)->firstWhere('id', $id)['name'] ?? null)->filter()->values()->all(),
        ];
    }

    /** @param bool $withPresets Platform only (JobDomain › Démarrage) : the preset families the convention brings — never on the public signup (no internal vocabulary) */
    public function preview(string $jobdomain, string $market, string $plan, ?int $conventionId, ?string $scope, bool $withPresets = false): array
    {
        $prospect = (new Company(['jobdomain_key' => $jobdomain, 'market_key' => $market, 'plan_key' => $plan]))
            ->forceFill(['default_convention_collective_id' => $conventionId, 'convention_confirmed_at' => $conventionId ? now() : null, 'convention_scope' => $scope]);
        $c = $this->resolver->resolve(['company' => $prospect, 'jobdomain_key' => $jobdomain, 'market_key' => $market, 'plan_key' => $plan]);
        $p = $conventionId ? $this->applier->plan($prospect) : ['functions' => [], 'leave_types' => [], 'to_verify' => 0, 'scope_required' => false];
        $cc = $conventionId ? ConventionCollective::find($conventionId) : null;
        $fieldLabels = FieldDefinition::query()->whereIn('code', array_column($c['fields'], 'code'))->pluck('label', 'code');
        $docLabels = DocumentType::query()->whereNull('company_id')->whereIn('code', array_column($c['documents'], 'code'))->pluck('label', 'code');
        $work = collect(['daily_rest_min_hours' => $c['work_time'], 'weekly_hours_max' => $c['work_time'], 'min_duration_minutes' => $c['breaks']])
            ->map(fn ($section, $key) => isset($section[$key]) ? ['value' => $section[$key]['value'], 'from' => $section[$key]['source'] === 'convention' ? 'convention' : 'country',
                'flagged' => $section[$key]['blocked'] !== [],
                // ADR-918.1 : never shown as compliant unless the rule it comes from is legally VALIDATED
                'verified' => ($section[$key]['review_status'] ?? null) === 'validated' && $section[$key]['blocked'] === []] : null)->filter()->all();

        $out = [
            'convention' => $cc ? ['id' => $cc->id, 'name' => $cc->short_name, 'idcc' => $cc->idcc] : null,
            'scope' => ['selected' => $scope, 'required' => $p['scope_required'],
                'options' => collect($c['scopes'])->where('validated', true)->map(fn ($s) => ['slug' => $s['slug'], 'label' => $s['label']])->values()->all()],
            'modules' => array_map(fn ($m) => ['key' => $m['key'], 'name' => $m['name'], 'offer' => $m['offer'], 'core' => (bool) ($m['core'] ?? false),
                // retour propriétaire : what may be shown to the prospect (the menus below still use every started module)
                'presentable' => \App\Core\Modules\ModuleCommercialPolicy::presentable($m['key'], $jobdomain)], $c['modules']),
            'functions' => array_map(fn ($f) => ['title' => $f['title'], 'coefficient' => $f['coefficient']], $p['functions']),
            'leave_types' => array_map(fn ($l) => ['label' => $l['label'], 'days' => $l['days']], $p['leave_types']),
            'fields' => array_values(array_map(fn ($f) => $fieldLabels[$f['code']] ?? $f['code'], $c['fields'])),
            'documents' => array_values(array_map(fn ($d) => $docLabels[$d['code']] ?? $d['code'], $c['documents'])),
            'contracts' => array_map(fn ($t) => $t['name'], $c['contract_templates']),
            'work' => $work,
            'to_verify' => $p['to_verify'] ?: count($c['blocked']),
            // what the convention brings that only an OPTIONAL module of this offer can use : said, never ticked
            'needs_options' => collect(\App\Core\Jobdomains\Modernization\VersionedCompanyInitializer::classifyModules(['workforce', 'workforce_leave'], $jobdomain, $plan))
                ->reject(fn ($m) => in_array($m['class'], ['core', 'included'], true) || ! $m['exists'])
                ->map(fn ($m) => ['key' => $m['key'], 'name' => $m['name'], 'for' => $m['key'] === 'workforce_leave' ? ['leave_types'] : ['functions', 'work']])
                ->filter(fn ($m) => $conventionId !== null)->values()->all(),
        ];
        if ($withPresets) { // ADR-934 — Platform « Aperçu Company » : the trade's job functions, their smart contract, the menus
            $jd = \App\Core\Jobdomains\Jobdomain::where('key', $jobdomain)->first();
            $fn = $jd ? app(\App\Modules\Platform\Jobdomains\JobdomainFunctions::class)->received($jd) : [];
            $out['job_functions'] = $fn;
            $out['document_codes'] = array_values(array_column($c['documents'], 'code')); // translated by the screen
            $out['menus'] = \App\Core\Navigation\NavBuilder::previewForModules(collect($c['modules'])->where('offer', 'included')->pluck('key')->all(), $jobdomain);
        }
        if ($withPresets) { // ADR-919 — as the applier will apply them (conditional JobDomain links of the convention)
            $out['preset_families'] = array_map(fn ($f) => ['kind' => $f['kind'], 'family_key' => $f['family_key'], 'version' => $f['version'] ?? null], $p['preset_families'] ?? []);
        }

        return $out;
    }
}
