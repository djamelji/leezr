<?php

namespace App\Modules\Platform\Jobdomains;

use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\DocumentType;
use App\Core\Fields\FieldDefinition;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Presets\JobdomainPresetLink;
use App\Core\Presets\Preset;
use App\Core\Presets\PresetService;
use App\Core\Requirements\RequirementLevel;
use App\Core\Workforce\ConventionCategory;
use App\Modules\Workforce\Contract\Services\ContractTemplateService;
use App\Modules\Workforce\Organization\OrganizationPreset;
use App\Modules\Workforce\Organization\OrganizationPresetStructureValidator;
use Illuminate\Validation\ValidationException;

/**
 * ADR-934 — the JOB FUNCTIONS of a trade (HR functions : driver, order picker…, never access roles), administered in the
 * JobDomain. Pure composition of what exists :
 *   - the function itself = a job role of the trade's ORGANIZATION preset (title, department, level, activities) plus its
 *     profile (category, coefficient, sub-sector, driving / sedentary staff, proposed access role) — draft, then publish ;
 *   - its requirements = items of the trade's REQUIREMENTS preset scoped to the function (`job_role_keys`), on canonical
 *     field / document definitions only (no new field) ;
 *   - its smart contract = ONE Platform contract template carrying the function key (ContractTemplateService).
 * Companies receive the published versions through the existing preset application ; nothing is copied elsewhere.
 */
final class JobdomainFunctions
{
    public const PROFILE = ['category', 'coefficient', 'sub_sector', 'staff_group', 'access_role'];

    public function show(Jobdomain $jd): array
    {
        $org = $this->latest('organization', $jd);
        $published = $this->published('organization', $jd);
        $structure = (array) ($org?->structure ?? []);
        $req = $this->latest('requirements', $jd);
        $items = collect((array) (($req?->content ?? [])['items'] ?? []));
        $templates = $this->templates($jd);
        $rbac = $this->published('rbac', $jd);

        $functions = collect((array) ($structure['job_roles'] ?? []))->map(function ($r) use ($items, $templates) {
            $tpl = $templates[$r['key']] ?? null;

            return $r + ['requirements' => $items->filter(fn ($i) => in_array($r['key'], (array) ($i['job_role_keys'] ?? []), true))->map(fn ($i) => ['kind' => $i['kind'], 'code' => $i['code'], 'level' => $i['level']])->values()->all(),
                'contract' => $tpl];
        })->values()->all();

        return [
            'functions' => $functions,
            'departments' => array_values((array) ($structure['departments'] ?? [])),
            'draft' => $org?->status === 'draft' || $req?->status === 'draft',
            'published_version' => $published?->version, 'family' => $org?->family_key,
            // ADR-934.7 : functions (hiring, contracts, planning) need the HR module ; say when the trade's offer does not
            // include it — the commercial decision itself stays in Platform › Modules
            'workforce_included' => in_array('workforce', (array) $jd->default_modules, true),
            'options' => [
                'activities' => \App\Core\Jobdomains\JobdomainCapabilities::activityKeys(\App\Core\Jobdomains\JobdomainCapabilities::for($jd->key)), // MF-4 : + the trade's own
                'categories' => ConventionCategory::usable('FR', null)->map(fn ($c) => ['key' => $c->key, 'label' => $c->label])->values()->all(),
                'access_roles' => collect((array) (($rbac?->content ?? [])['roles'] ?? []))->map(fn ($r) => ['key' => $r['key'], 'name' => $r['name'] ?? $r['key']])->values()->all(),
                'documents' => DocumentType::where('is_system', true)->where('scope', DocumentType::SCOPE_COMPANY_USER)->orderBy('code')->get(['code', 'label'])->map(fn ($d) => ['code' => $d->code, 'label' => $d->label])->all(),
                'fields' => FieldDefinition::whereNull('company_id')->where('scope', FieldDefinition::SCOPE_COMPANY_USER)->orderBy('code')->get(['code', 'label'])->map(fn ($f) => ['code' => $f->code, 'label' => $f->label])->all(),
            ],
        ];
    }

    /** ADR-934 — what a company created NOW receives : the functions of the PUBLISHED organization preset with their published smart contract */
    public function received(Jobdomain $jd): array
    {
        $org = $this->published('organization', $jd);
        $req = $this->published('requirements', $jd);
        $items = collect((array) (($req?->content ?? [])['items'] ?? []));
        $templates = $this->templates($jd);

        return collect((array) (($org?->structure ?? [])['job_roles'] ?? []))->map(fn ($r) => [
            'key' => $r['key'], 'title' => $r['title'], 'category' => $r['category'] ?? null, 'coefficient' => $r['coefficient'] ?? null, 'staff_group' => $r['staff_group'] ?? null,
            'requirements' => $items->filter(fn ($i) => in_array($r['key'], (array) ($i['job_role_keys'] ?? []), true))->pluck('code')->values()->all(),
            'contract' => ($t = $templates[$r['key']] ?? null) && $t['published_id'] ? ['name' => $t['name'], 'version' => $t['published_version'], 'contract_types' => $t['contract_types'], 'legal_status' => $t['legal_status']] : null,
        ])->values()->all();
    }

    /** saves the functions (and departments) into a DRAFT of the trade's organization preset ; the requirements per function into a draft of its requirements preset */
    public function store(Jobdomain $jd, array $functions, array $departments, ?int $by): array
    {
        $org = $this->draft('organization', $jd, $by);
        $roles = collect($functions)->map(fn ($f) => array_filter([
            'key' => $f['key'], 'title' => $f['title'], 'department_key' => $f['department_key'] ?? null, 'level' => $f['level'] ?? null,
            'activities' => array_values((array) ($f['activities'] ?? [])),
        ] + array_intersect_key($f, array_flip(self::PROFILE)), fn ($v) => $v !== null && $v !== '' && $v !== []))->values()->all();
        $structure = ['departments' => array_values($departments), 'job_roles' => $roles];
        $errors = OrganizationPresetStructureValidator::validate(['jobdomain_key' => $jd->key, 'market_key' => $org->market_key, 'structure' => $structure]);
        if ($errors) {
            throw ValidationException::withMessages(['functions' => $errors]);
        }
        $org->update(['structure' => $structure, 'updated_by' => $by]);

        // requirements scoped to the functions : the trade's other requirements are kept as they are
        $keys = array_column($roles, 'key');
        $req = $this->latest('requirements', $jd) ? $this->draft('requirements', $jd, $by) : null;
        $items = collect((array) (($req->content ?? [])['items'] ?? []))->filter(fn ($i) => empty($i['job_role_keys']) || ! array_intersect((array) $i['job_role_keys'], $keys))->values();
        $order = (int) $items->max('order') + 10;
        foreach ($functions as $f) {
            foreach ((array) ($f['requirements'] ?? []) as $r) {
                $items->push(['kind' => $r['kind'], 'code' => $r['code'], 'level' => $r['level'] ?? RequirementLevel::DEFAULT, 'subject' => 'person',
                    'job_role_keys' => [$f['key']], 'order' => $order += 10, 'origin' => 'jobdomain:'.$jd->key]);
            }
        }
        if ($req) {
            PresetService::updateDraft($req, ['content' => ['items' => $items->all()]], $by);
        } elseif ($items->isNotEmpty()) { // ADR-934.5 : the trade's first requirements start its own family
            $this->startFamily('requirements', $jd, $by, ['items' => $items->all()]);
        }

        JobdomainRoles::broadcast($jd, 'functions_changed'); // MF-5 realtime
        return $this->show($jd);
    }

    /** publishes the drafts (organization + requirements) : companies created from now on receive them */
    public function publish(Jobdomain $jd, ?int $by): array
    {
        foreach (['organization', 'requirements'] as $kind) {
            $latest = $this->latest($kind, $jd);
            if ($latest && $latest->status === 'draft') {
                PresetService::publish($latest, $by);
                $this->linkStarted($kind, $jd, $latest->family_key);
            }
        }

        JobdomainRoles::broadcast($jd, 'functions_changed'); // MF-5 realtime
        return $this->show($jd);
    }

    /**
     * ADR-934.1 — ADDITIVE application of job functions (an environment's data operation, rejouable) : new versions are
     * built from the PUBLISHED ones — a pending draft somebody else is editing is never taken nor published ; only the
     * functions whose key is absent are added (an existing function is never changed) ; requirements are added for them
     * only ; smart contracts are created as DRAFTS (never published, legal status « example, not validated »). Existing
     * companies are untouched (presets are applied at company creation).
     *
     * @return array{added: list<string>, organization_version: ?int, requirements_version: ?int, contracts_created: list<string>}
     */
    public function applyAdditive(Jobdomain $jd, array $functions, ?int $by = null): array
    {
        $out = ['added' => [], 'organization_version' => null, 'requirements_version' => null, 'contracts_created' => [], 'forked' => []];
        $org = $this->published('organization', $jd);
        abort_if($org === null, 422, 'The trade has no published organization preset.');
        $structure = (array) $org->structure;
        $existing = array_column((array) ($structure['job_roles'] ?? []), 'key');
        $add = array_values(array_filter($functions, fn ($f) => ! in_array($f['key'], $existing, true)));
        if ($add) {
            if ($f = $this->ownFamily('organization', $jd, $by)) { // a copy of the same published structure, this trade's own
                $out['forked'][] = $f;
                $org = $this->published('organization', $jd);
                $structure = (array) $org->structure;
            }
            $structure['job_roles'] = [...(array) ($structure['job_roles'] ?? []), ...array_map(fn ($f) => array_filter(array_diff_key($f, ['requirements' => 1]), fn ($v) => $v !== null && $v !== '' && $v !== []), $add)];
            $errors = OrganizationPresetStructureValidator::validate(['jobdomain_key' => $jd->key, 'market_key' => $org->market_key, 'structure' => $structure]);
            abort_if($errors !== [], 422, implode(', ', $errors));
            $v = (int) OrganizationPreset::where('family_key', $org->family_key)->max('version') + 1;
            $draft = OrganizationPreset::create(['key' => $org->family_key.'_v'.$v, 'family_key' => $org->family_key, 'label' => $org->label, 'jobdomain_key' => $org->jobdomain_key,
                'market_key' => $org->market_key, 'org_profile_key' => $org->org_profile_key, 'version' => $v, 'status' => 'draft', 'structure' => $structure,
                'description' => $org->description, 'created_by' => $by, 'updated_by' => $by]);
            PresetService::publish($draft, $by);
            $out['organization_version'] = $v;
            $out['added'] = array_column($add, 'key');

            $reqItems = collect($add)->flatMap(fn ($f) => collect((array) ($f['requirements'] ?? []))->map(fn ($r) => ['kind' => $r['kind'], 'code' => $r['code'], 'level' => $r['level'] ?? RequirementLevel::DEFAULT,
                'subject' => 'person', 'job_role_keys' => [$f['key']], 'origin' => 'jobdomain:'.$jd->key]))->values();
            if ($reqItems->isNotEmpty() && ($f = $this->ownFamily('requirements', $jd, $by))) {
                $out['forked'][] = $f;
            }
            $req = $this->published('requirements', $jd);
            if ($req && $reqItems->isNotEmpty()) {
                $items = collect((array) (($req->content ?? [])['items'] ?? []));
                $order = (int) $items->max('order');
                $new = PresetService::createDraft('requirements', ['family_key' => $req->family_key, 'label' => $req->label, 'jobdomain_key' => $req->jobdomain_key, 'market_key' => $req->market_key,
                    'requires_modules' => $req->requires_modules, 'content' => ['items' => [...$items->all(), ...$reqItems->map(fn ($i) => $i + ['order' => $order += 10])->all()]]], $by);
                PresetService::publish($new, $by);
                $out['requirements_version'] = $new->version;
            }
        }
        foreach ($functions as $f) {
            $had = DocumentTemplate::whereNull('company_id')->where('subject_type', ContractTemplateService::SUBJECT)->get()
                ->contains(fn ($t) => ContractTemplateService::attrs($t)['jobdomain_key'] === $jd->key && in_array($f['key'], ContractTemplateService::attrs($t)['function_keys'], true));
            if (! $had) {
                $this->contractTemplate($jd, $f['key'], $f['title'], $by);
                $out['contracts_created'][] = $f['key'];
            }
        }

        return $out;
    }

    /** the smart contract of a function : its Platform template (created with a common base and conditional clauses when missing) */
    public function contractTemplate(Jobdomain $jd, string $functionKey, string $title, ?int $by): DocumentTemplate
    {
        $existing = DocumentTemplate::whereNull('company_id')->where('subject_type', ContractTemplateService::SUBJECT)->orderByDesc('version')->get()
            ->first(fn ($t) => ContractTemplateService::attrs($t)['jobdomain_key'] === $jd->key && in_array($functionKey, ContractTemplateService::attrs($t)['function_keys'], true));
        if ($existing) {
            return $existing;
        }

        return ContractTemplateService::platformCreate([
            'code' => 'contract_'.$jd->key.'_'.$functionKey, 'name' => 'Contrat type — '.$title, 'jobdomain_key' => $jd->key, 'market_key' => 'FR',
            'function_keys' => [$functionKey], 'contract_types' => ['cdi', 'cdd'],
            'requires' => ['cdd' => ['contract.end_date', 'contract.cdd_reason']],
            'body_html' => self::skeleton(),
        ], (int) $by);
    }

    /** a common base and the conditional clauses per contract type — a starting point the Platform author rewrites */
    public static function skeleton(): string
    {
        return '<h1>{{#if contract.contract_type == cdd}}Contrat de travail à durée déterminée{{else}}Contrat de travail à durée indéterminée{{/if}}</h1>'
            .'<p>Entre {{ company.name }}, {{ company.address_full }}, et {{ employee.full_name }}.</p>'
            .'<h2>Article 1 — Engagement</h2><p>{{ employee.full_name }} est engagé(e) en qualité de {{ function.title }}{{#if contract.professional_category}}, catégorie {{ contract.professional_category }}{{/if}}{{#if contract.classification_coefficient}}, coefficient {{ contract.classification_coefficient }}{{/if}}, à compter du {{ contract.start_date_formatted }}.</p>'
            .'{{#if contract.contract_type == cdd}}<h2>Article 2 — Durée et motif</h2><p>Le présent contrat est conclu pour la période du {{ contract.start_date_formatted }} au {{ contract.end_date_formatted }}, pour le motif suivant : {{ contract.cdd_reason }}.</p>'
            .'{{else}}<h2>Article 2 — Durée</h2><p>Le présent contrat est conclu pour une durée indéterminée.</p>{{/if}}'
            .'{{#if contract.probation_end_date}}<h2>Article 3 — Période d\'essai</h2><p>Le contrat ne deviendra définitif qu\'à l\'issue d\'une période d\'essai se terminant le {{ contract.probation_end_date_formatted }}.</p>{{/if}}'
            .'<h2>Article 4 — Durée du travail</h2><p>{{#if contract.part_time}}Temps partiel : {{ contract.weekly_hours }} heures par semaine.{{else}}Durée hebdomadaire : {{ contract.weekly_hours }} heures.{{/if}}</p>'
            .'{{#if contract.convention_name}}<h2>Article 5 — Convention collective</h2><p>Le contrat est régi par la {{ contract.convention_name }} (IDCC {{ contract.convention_idcc }}).</p>{{/if}}';
    }

    /**
     * ADR-934.2 — ISOLATION of trades : when this trade's preset family is also linked to another trade, it gets its OWN
     * family first — an identical copy of the published version (nothing anybody receives changes), linked to this trade
     * only ; the other trades keep the original family untouched. Returns the new family key, or null when already own.
     */
    public function ownFamily(string $kind, Jobdomain $jd, ?int $by): ?string
    {
        $link = $this->link($kind, $jd);
        if (! $link || ! JobdomainPresetLink::where('kind', $kind)->where('family_key', $link->family_key)->where('jobdomain_key', '!=', $jd->key)->exists()) {
            return null;
        }
        $src = $this->published($kind, $jd) ?? $this->latest($kind, $jd);
        abort_if($src === null, 422, "No {$kind} preset to copy.");
        $family = $jd->key.'_'.$kind;
        for ($i = 2; ($kind === 'organization' ? OrganizationPreset::query() : Preset::query())->where('family_key', $family)->exists(); $i++) {
            $family = $jd->key.'_'.$kind.'_'.$i;
        }
        if ($kind === 'organization') {
            $copy = OrganizationPreset::create(['key' => $family.'_v1', 'family_key' => $family, 'label' => $src->label, 'jobdomain_key' => $jd->key, 'market_key' => $src->market_key,
                'org_profile_key' => $src->org_profile_key, 'version' => 1, 'status' => 'draft', 'structure' => $src->structure, 'description' => $src->description, 'created_by' => $by, 'updated_by' => $by]);
        } else {
            $copy = PresetService::createDraft($kind, ['family_key' => $family, 'label' => $src->label, 'jobdomain_key' => $jd->key, 'market_key' => $src->market_key,
                'requires_modules' => $src->requires_modules, 'content' => $src->content], $by);
        }
        PresetService::publish($copy, $by);
        $link->update(['family_key' => $family, 'pinned_version' => null]);
        app(\App\Core\Audit\AuditLogger::class)->logPlatform('jobdomain.preset_family_forked', 'jobdomain', $jd->key, ['metadata' => ['kind' => $kind, 'from' => $src->family_key, 'to' => $family, 'version' => $src->version]]);

        return $family;
    }

    /**
     * ADR-934.2 — remediation : items this trade added to a family it SHARED (origin « jobdomain:<key> », scoped to its
     * functions) are removed from that shared family by a new published version ; the trade keeps them in its own family.
     */
    public function cleanShared(Jobdomain $jd, string $sharedFamily, ?int $by): ?int
    {
        $pub = Preset::where('kind', 'requirements')->where('family_key', $sharedFamily)->where('status', 'published')->orderByDesc('version')->first();
        if (! $pub) {
            return null;
        }
        $items = collect((array) (($pub->content ?? [])['items'] ?? []));
        $kept = $items->reject(fn ($i) => ($i['origin'] ?? null) === 'jobdomain:'.$jd->key)->values();
        if ($kept->count() === $items->count()) {
            return null;
        }
        $new = PresetService::createDraft('requirements', ['family_key' => $sharedFamily, 'label' => $pub->label, 'jobdomain_key' => $pub->jobdomain_key, 'market_key' => $pub->market_key,
            'requires_modules' => $pub->requires_modules, 'content' => ['items' => $kept->all()]], $by);
        PresetService::publish($new, $by);

        return $new->version;
    }

    private function link(string $kind, Jobdomain $jd): ?JobdomainPresetLink
    {
        return JobdomainPresetLink::where('jobdomain_key', $jd->key)->where('kind', $kind)->orderBy('sort_order')->first();
    }

    /**
     * MF-5 — the trade's ACCESS roles (its RBAC preset : latest non-archived version), read for the unified « Rôles du
     * métier » : key, name, administrative flag, number of permission sets.
     *
     * @return list<array{key: string, name: string, is_administrative: bool, bundles: int}>
     */
    public function accessRoles(Jobdomain $jd): array
    {
        $rbac = $this->latest('rbac', $jd);
        // a trade without its own access preset yet : the access roles its companies receive (its default roles)
        $roles = $rbac ? (array) (($rbac->content ?? [])['roles'] ?? [])
            : collect((array) $jd->default_roles)->map(fn ($r, $k) => ['key' => $k] + (array) $r)->values()->all();

        return collect($roles)->map(fn ($r) => [
            'key' => (string) $r['key'], 'name' => (string) ($r['name'] ?? $r['key']),
            'is_administrative' => (bool) ($r['is_administrative'] ?? false), 'bundles' => count((array) ($r['bundles'] ?? [])),
        ])->values()->all();
    }

    private function versions(string $kind, Jobdomain $jd)
    {
        $link = $this->link($kind, $jd);
        if ($link) {
            return PresetService::familyVersions($kind, $link->family_key);
        }
        // ADR-934.5 : the trade's own family started by a first save, not linked until it is published
        $own = $this->startedFamily($kind, $jd);

        return $own ? PresetService::familyVersions($kind, $own) : collect();
    }

    /** ADR-934.5 — the unlinked family this trade started (only its own versions, never another trade's family) */
    private function startedFamily(string $kind, Jobdomain $jd): ?string
    {
        $model = $kind === 'organization' ? OrganizationPreset::query() : Preset::query()->where('kind', $kind);
        $base = substr($jd->key.'_'.$kind, 0, 76);
        $family = $model->where('jobdomain_key', $jd->key)->where(fn ($q) => $q->where('family_key', $base)->orWhere('family_key', 'like', $base.'_%'))
            ->orderByDesc('id')->value('family_key');

        return $family && ! JobdomainPresetLink::where('kind', $kind)->where('family_key', $family)->exists() ? $family : null;
    }

    private function latest(string $kind, Jobdomain $jd): OrganizationPreset|Preset|null
    {
        return $this->versions($kind, $jd)->where('status', '!=', 'archived')->sortByDesc('version')->first();
    }

    private function published(string $kind, Jobdomain $jd): OrganizationPreset|Preset|null
    {
        return $this->versions($kind, $jd)->where('status', 'published')->sortByDesc('version')->first();
    }

    /**
     * ADR-934.5 — a trade without any family of this kind yet (a fresh environment) : its OWN family starts here as a
     * DRAFT v1, not linked — companies receive nothing until « Publier », which links it to this trade only.
     * `$content` : the requirements items (a requirements preset is never empty).
     */
    private function startFamily(string $kind, Jobdomain $jd, ?int $by, array $content = []): OrganizationPreset|Preset
    {
        $base = substr($jd->key.'_'.$kind, 0, 76);
        $family = $base;
        for ($i = 2; ($kind === 'organization' ? OrganizationPreset::query() : Preset::query())->where('family_key', $family)->exists(); $i++) {
            $family = $base.'_'.$i;
        }
        $label = $jd->label.' — '.($kind === 'organization' ? 'fonctions' : 'exigences');
        app(\App\Core\Audit\AuditLogger::class)->logPlatform('jobdomain.preset_family_started', 'jobdomain', $jd->key, ['actorId' => $by, 'metadata' => ['kind' => $kind, 'family' => $family]]);

        return $kind === 'organization'
            ? OrganizationPreset::create(['key' => $family.'_v1', 'family_key' => $family, 'label' => $label, 'jobdomain_key' => $jd->key, 'market_key' => null,
                'org_profile_key' => null, 'version' => 1, 'status' => 'draft', 'structure' => ['departments' => [], 'job_roles' => []], 'created_by' => $by, 'updated_by' => $by])
            : PresetService::createDraft($kind, ['family_key' => $family, 'label' => $label, 'jobdomain_key' => $jd->key, 'market_key' => null, 'content' => $content], $by);
    }

    /** ADR-934.5 — on publication, a started family becomes the trade's recommendation (other links kept) */
    private function linkStarted(string $kind, Jobdomain $jd, string $family): void
    {
        if ($this->link($kind, $jd)) {
            return;
        }
        $links = JobdomainPresetLink::where('jobdomain_key', $jd->key)->orderBy('sort_order')->get()
            ->map(fn ($l) => ['kind' => $l->kind, 'family_key' => $l->family_key, 'market_key' => $l->market_key, 'pinned_version' => $l->pinned_version])->values()->all();
        $links[] = ['kind' => $kind, 'family_key' => $family, 'market_key' => null, 'pinned_version' => null];
        PresetService::setRecommendations($jd->key, $links);
    }

    /** the family's draft, created from the latest published version when none exists (the published one stays immutable) */
    private function draft(string $kind, Jobdomain $jd, ?int $by): OrganizationPreset|Preset
    {
        $this->ownFamily($kind, $jd, $by); // ADR-934.2 : never write into a family another trade receives
        $latest = $this->latest($kind, $jd) ?? $this->startFamily($kind, $jd, $by);
        if ($latest->status === 'draft') {
            return $latest;
        }
        if ($kind === 'organization') {
            $v = (int) OrganizationPreset::where('family_key', $latest->family_key)->max('version') + 1;

            return OrganizationPreset::create(['key' => $latest->family_key.'_v'.$v, 'family_key' => $latest->family_key, 'label' => $latest->label, 'jobdomain_key' => $latest->jobdomain_key,
                'market_key' => $latest->market_key, 'org_profile_key' => $latest->org_profile_key, 'version' => $v, 'status' => 'draft', 'structure' => $latest->structure,
                'description' => $latest->description, 'created_by' => $by, 'updated_by' => $by]);
        }

        return PresetService::createDraft($kind, ['family_key' => $latest->family_key, 'label' => $latest->label, 'jobdomain_key' => $latest->jobdomain_key,
            'market_key' => $latest->market_key, 'content' => $latest->content, 'requires_modules' => $latest->requires_modules], $by);
    }

    /** function key => its smart contract (latest version, published version, contract types, requirements) */
    private function templates(Jobdomain $jd): array
    {
        $out = [];
        $rows = DocumentTemplate::whereNull('company_id')->where('subject_type', ContractTemplateService::SUBJECT)->orderBy('version')->get()
            ->filter(fn ($t) => ContractTemplateService::attrs($t)['jobdomain_key'] === $jd->key);
        foreach ($rows as $t) {
            $a = ContractTemplateService::attrs($t);
            foreach ($a['function_keys'] as $k) {
                $cur = $out[$k] ?? ['id' => null, 'published_id' => null, 'versions' => 0];
                // ADR-934.2 — ONE state the trade reads : none / draft / in_review / ready (validated, not yet published) /
                // published / published_unvalidated (published before the review circuit : legal validation missing)
                $state = match (true) {
                    $t->is_active && $a['legal_status'] === 'validated' => 'published',
                    $t->is_active => 'published_unvalidated',
                    $a['legal_status'] === 'in_review' => 'in_review',
                    $a['legal_status'] === 'validated' => 'ready',
                    default => 'draft',
                };
                $out[$k] = ['id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'version' => $t->version, 'status' => $a['status'], 'legal_status' => $a['legal_status'], 'state' => $state,
                    'legal_review' => ($t->metadata ?? [])['legal_review'] ?? null,
                    'contract_types' => $a['contract_types'], 'requires' => $a['requires'], 'published_id' => $t->is_active ? $t->id : $cur['published_id'],
                    'published_version' => $t->is_active ? $t->version : ($cur['published_version'] ?? null), 'versions' => $cur['versions'] + 1];
            }
        }

        return $out;
    }
}
