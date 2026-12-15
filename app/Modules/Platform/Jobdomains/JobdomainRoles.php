<?php

namespace App\Modules\Platform\Jobdomains;

use App\Core\Documents\DocumentTemplate;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRole;
use App\Modules\Workforce\Contract\Services\ContractTemplateService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * MF-5 — « Rôles du métier » : ONE list of the trade's roles, each the canonical identity (JobdomainRole) that links,
 * explicitly, the engines that keep their own responsibility :
 *   - the job function (organization preset : identity, activities ; requirements preset : information and documents ;
 *     contract templates : the contracts that serve it) ;
 *   - the main access proposed (RBAC preset role : permission sets) — shared by several roles when relevant.
 * No engine is merged and no company data is read or written : a company receives the published presets as before.
 * Changing a role's access never touches a contract ; an administrative role never requires a contract, a population or a
 * qualification.
 */
final class JobdomainRoles
{
    public function __construct(private readonly JobdomainFunctions $functions) {}

    /**
     * The roles of the trade, each with what it is made of and what it still lacks, plus the engine items no role links
     * yet (created elsewhere : shown, to attach — never silently).
     */
    public function list(Jobdomain $jd): array
    {
        $fx = $this->functions->show($jd);
        $functions = collect($fx['functions'])->keyBy('key');
        $access = collect($this->functions->accessRoles($jd))->keyBy('key');
        $templates = $this->templates($jd);
        $roles = JobdomainRole::where('jobdomain_id', $jd->id)->orderBy('sort')->orderBy('id')->get();

        $rows = $roles->map(function (JobdomainRole $r) use ($jd, $functions, $access, $templates, $roles) {
            $f = $r->function_key ? $functions->get($r->function_key) : null;
            $a = $r->access_role_key ? $access->get($r->access_role_key) : null;
            $contracts = $r->function_key ? array_values(array_filter($templates, fn ($t) => self::serves($t, $jd->key, $r->function_key))) : [];
            $professional = $r->kind === 'professional';
            $missing = array_values(array_filter([
                $professional && ! $f ? 'function' : null,
                ! $a ? 'access' : null,
                $professional && $f && ! $contracts ? 'contract' : null,
                $r->access_link === 'proposed' ? 'access_link' : null,
            ]));

            return [
                'id' => $r->id, 'key' => $r->key, 'kind' => $r->kind,
                'label' => $f['title'] ?? $r->label ?? $a['name'] ?? Str::headline($r->key),
                'function' => $f ? ['key' => $f['key'], 'title' => $f['title'], 'department_key' => $f['department_key'] ?? null,
                    'activities' => $f['activities'] ?? [], 'category' => $f['category'] ?? null, 'coefficient' => $f['coefficient'] ?? null,
                    'requirements' => $f['requirements'] ?? []] : null,
                'function_link' => $r->function_link,
                'access' => $a ? $a + ['shared_with' => $roles->where('access_role_key', $a['key'])->where('id', '!=', $r->id)->count()] : null,
                'access_link' => $r->access_link,
                'contracts' => $contracts,
                'missing' => $missing,
            ];
        })->values()->all();

        $linkedFunctions = $roles->pluck('function_key')->filter()->all();
        $linkedAccess = $roles->pluck('access_role_key')->filter()->all();

        return [
            'roles' => $rows,
            'unlinked' => [
                'functions' => $functions->reject(fn ($f) => in_array($f['key'], $linkedFunctions, true))->map(fn ($f) => ['key' => $f['key'], 'title' => $f['title']])->values()->all(),
                'access' => $access->reject(fn ($a) => in_array($a['key'], $linkedAccess, true))->values()->all(),
            ],
            'access_roles' => $access->values()->all(),
            'draft' => $fx['draft'], 'published_version' => $fx['published_version'],
        ];
    }

    /**
     * Proposes the roles of a trade from what exists (migration ; idempotent : only what no role covers yet).
     *   - each job function becomes a professional role ; its access is the one its profile names (Platform's own choice :
     *     confirmed) or, failing that, the access role with the same key (a suggestion : proposed) ;
     *   - each access role no role uses becomes a role on its own : administrative when the access is administrative,
     *     otherwise a professional role whose job function is still to write.
     *
     * @return int roles created
     */
    public function backfill(Jobdomain $jd): int
    {
        $existing = JobdomainRole::where('jobdomain_id', $jd->id)->get();
        $access = collect($this->functions->accessRoles($jd))->keyBy('key');
        $created = 0;
        $sort = (int) $existing->max('sort');
        $usedAccess = $existing->pluck('access_role_key')->filter()->all();

        foreach ($this->functions->show($jd)['functions'] as $f) {
            if ($existing->firstWhere('function_key', $f['key'])) {
                continue;
            }
            [$accessKey, $link] = match (true) {
                ! empty($f['access_role']) && $access->has($f['access_role']) => [$f['access_role'], 'confirmed'],
                $access->has($f['key']) => [$f['key'], 'proposed'],
                default => [null, null],
            };
            $this->make($jd, $f['key'], 'professional', $f['key'], $accessKey, $link, $sort += 10);
            $usedAccess[] = $accessKey;
            $created++;
        }
        foreach ($access as $a) {
            if (in_array($a['key'], $usedAccess, true) || $existing->firstWhere('key', $a['key'])) {
                continue;
            }
            $this->make($jd, $a['key'], $a['is_administrative'] ? 'administrative' : 'professional', null, $a['key'], 'confirmed', $sort += 10);
            $created++;
        }

        return $created;
    }

    /** A new role : its access (optional, explicit) and, for a professional role, its job function written in the draft. */
    public function create(Jobdomain $jd, array $data, ?int $by): array
    {
        $kind = $data['kind'];
        $key = $this->freeKey($jd, $data['key'] ?? Str::slug($data['label'], '_'));
        $this->assertAccess($jd, $data['access_role_key'] ?? null);
        $functionKey = null;
        if ($kind === 'professional') {
            $functionKey = $this->addFunction($jd, $key, $data['label'], $by);
        }
        $sort = (int) JobdomainRole::where('jobdomain_id', $jd->id)->max('sort') + 10;
        $role = $this->make($jd, $key, $kind, $functionKey, $data['access_role_key'] ?? null, ($data['access_role_key'] ?? null) ? 'confirmed' : null, $sort, $by);
        $role->update(['label' => $data['label']]);
        $this->audit('jobdomain.role_created', $jd, $by, ['role' => $key, 'kind' => $kind, 'access' => $data['access_role_key'] ?? null]);

        return $this->list($jd);
    }

    /**
     * Platform decides a role's links : its kind, its main access (confirmed — never inferred again), its job function
     * (attach an existing unlinked function, or write a new one for a professional role that has none).
     */
    public function update(Jobdomain $jd, JobdomainRole $role, array $data, ?int $by): array
    {
        $patch = ['updated_by' => $by];
        if (isset($data['label']) && empty($data['write_function'])) {
            $patch['label'] = $data['label']; // a job role's displayed name stays its job sheet title
        }
        if (array_key_exists('kind', $data)) {
            $patch['kind'] = $data['kind'];
        }
        if (array_key_exists('access_role_key', $data)) {
            $this->assertAccess($jd, $data['access_role_key']);
            $patch['access_role_key'] = $data['access_role_key'];
            $patch['access_link'] = $data['access_role_key'] ? 'confirmed' : null;
        }
        if (! empty($data['confirm_access']) && $role->access_role_key) {
            $patch['access_link'] = 'confirmed';
        }
        if (array_key_exists('function_key', $data) && $data['function_key'] !== $role->function_key) {
            $key = $data['function_key'];
            if ($key !== null) {
                $known = collect($this->functions->show($jd)['functions'])->pluck('key')->all();
                if (! in_array($key, $known, true) || JobdomainRole::where('jobdomain_id', $jd->id)->where('function_key', $key)->exists()) {
                    throw ValidationException::withMessages(['function_key' => __('This job function does not exist or already belongs to a role.')]);
                }
            }
            $patch['function_key'] = $key;
            $patch['function_link'] = $key ? 'confirmed' : null;
        }
        if (! empty($data['write_function']) && ! $role->function_key) {
            $patch['function_key'] = $this->addFunction($jd, $role->key, $data['label'] ?? Str::headline($role->key), $by);
            $patch['function_link'] = 'confirmed';
            $patch['kind'] = 'professional';
        }
        $before = $role->only(['label', 'kind', 'function_key', 'access_role_key', 'access_link']);
        $role->update($patch);
        $this->audit('jobdomain.role_updated', $jd, $by, ['role' => $role->key, 'before' => $before, 'after' => $role->only(array_keys($before))]);

        return $this->list($jd);
    }

    /**
     * Removes the role identity. The engines keep their items (a job function or an access role used by companies is
     * never deleted from here) : they are listed as unlinked, to attach to another role or to remove in their editor.
     */
    public function remove(Jobdomain $jd, JobdomainRole $role, ?int $by = null): array
    {
        $this->audit('jobdomain.role_removed', $jd, $by, ['role' => $role->key] + $role->only(['kind', 'function_key', 'access_role_key']));
        $role->delete();

        return $this->list($jd);
    }

    /**
     * The contract templates of the trade and the common ones (no trade), latest version of each, with the roles of THIS
     * trade they serve and how many other trades use a common one.
     *
     * @return list<array<string, mixed>>
     */
    public function templates(Jobdomain $jd): array
    {
        $rows = DocumentTemplate::whereNull('company_id')->where('subject_type', ContractTemplateService::SUBJECT)->orderByDesc('version')->get()
            ->filter(fn ($t) => in_array(ContractTemplateService::attrs($t)['jobdomain_key'], [$jd->key, null], true))
            ->unique(fn ($t) => $t->code ?? $t->id);

        return $rows->map(function ($t) use ($jd) {
            $a = ContractTemplateService::attrs($t);

            return ['id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'version' => $t->version, 'status' => $a['status'],
                'legal_status' => $a['legal_status'], 'is_active' => (bool) $t->is_active, 'common' => $a['jobdomain_key'] === null,
                'function_keys' => $a['function_keys'], 'serves' => $a['serves'], 'contract_types' => $a['contract_types'], 'market_key' => $a['market_key'],
                // a common model : the other trades it serves (visible before changing it)
                'other_trades' => array_values(array_unique(array_filter(array_map(fn ($s) => explode(':', $s)[0], $a['serves']), fn ($k) => $k !== $jd->key)))];
        })->values()->all();
    }

    /** does this template serve this trade role : the trade's own template by function key, a common one by explicit association */
    public static function serves(array $t, string $jobdomainKey, string $functionKey): bool
    {
        return $t['common'] ? in_array($jobdomainKey.':'.$functionKey, $t['serves'], true) : in_array($functionKey, $t['function_keys'], true);
    }

    /**
     * Associates an existing template with a professional role — no copy : the trade's template lists the function, a
     * common template records « trade:function ». The association is not the text : no new version, no new legal review.
     * Applied to every version of the model (its history serves the same roles).
     */
    public function attach(Jobdomain $jd, JobdomainRole $role, int $templateId, ?int $by, bool $detach = false): array
    {
        if (! $role->function_key) {
            throw ValidationException::withMessages(['template_id' => __('An administrative role has no contract template.')]);
        }
        $tpl = DocumentTemplate::whereNull('company_id')->where('subject_type', ContractTemplateService::SUBJECT)->findOrFail($templateId);
        $a = ContractTemplateService::attrs($tpl);
        if (! in_array($a['jobdomain_key'], [$jd->key, null], true)) {
            throw ValidationException::withMessages(['template_id' => __('This template belongs to another trade.')]);
        }
        [$field, $value] = $a['jobdomain_key'] === null ? ['serves', $jd->key.':'.$role->function_key] : ['function_keys', $role->function_key];
        $versions = DocumentTemplate::whereNull('company_id')->where('subject_type', ContractTemplateService::SUBJECT)
            ->when($tpl->code, fn ($q) => $q->where('code', $tpl->code), fn ($q) => $q->whereKey($tpl->id))->get();
        foreach ($versions as $v) {
            $meta = $v->metadata ?? [];
            $list = array_values(array_unique((array) ($meta[$field] ?? [])));
            $meta[$field] = $detach ? array_values(array_diff($list, [$value])) : array_values(array_unique([...$list, $value]));
            $v->metadata = $meta;
            $v->save();
        }
        $this->audit($detach ? 'jobdomain.role_contract_detached' : 'jobdomain.role_contract_attached', $jd, $by, ['role' => $role->key, 'template' => $tpl->code ?? $tpl->id, 'field' => $field]);

        return $this->list($jd);
    }

    /**
     * MF-5 — « duplicate to adapt » from a role sheet : the template is copied as this trade's own draft, the copy takes
     * the source's place for THIS role (the source keeps serving its other roles and trades), and the editor opens on it.
     */
    public function duplicateFor(Jobdomain $jd, JobdomainRole $role, int $templateId, ?int $by): array
    {
        if (! $role->function_key) {
            throw ValidationException::withMessages(['template_id' => __('An administrative role has no contract template.')]);
        }
        $src = DocumentTemplate::whereNull('company_id')->where('subject_type', ContractTemplateService::SUBJECT)->findOrFail($templateId);
        if (! in_array(ContractTemplateService::attrs($src)['jobdomain_key'], [$jd->key, null], true)) {
            throw ValidationException::withMessages(['template_id' => __('This template belongs to another trade.')]);
        }
        $copy = ContractTemplateService::platformDuplicate($src->id, $jd->key, (int) $by);
        $t = collect($this->templates($jd))->firstWhere('id', $src->id) ?? collect($this->templates($jd))->firstWhere('code', $src->code);
        if ($t && self::serves($t, $jd->key, $role->function_key)) {
            $this->attach($jd, $role, $src->id, $by, true);
        }

        return ['template_id' => $copy->id, 'roles' => $this->attach($jd, $role, $copy->id, $by)];
    }

    private function audit(string $action, Jobdomain $jd, ?int $by, array $metadata): void
    {
        app(\App\Core\Audit\AuditLogger::class)->logPlatform($action, 'jobdomain', $jd->key, ['actorId' => $by, 'metadata' => $metadata]);
        self::broadcast($jd, $action);
    }

    private function make(Jobdomain $jd, string $key, string $kind, ?string $functionKey, ?string $accessKey, ?string $accessLink, int $sort, ?int $by = null): JobdomainRole
    {
        return JobdomainRole::create(['jobdomain_id' => $jd->id, 'key' => $key, 'kind' => $kind,
            'function_key' => $functionKey, 'function_link' => $functionKey ? 'confirmed' : null,
            'access_role_key' => $accessKey, 'access_link' => $accessKey ? $accessLink : null, 'sort' => $sort, 'created_by' => $by]);
    }

    /** writes the job function in the organization draft (the trade's other functions are kept as they are) */
    private function addFunction(Jobdomain $jd, string $key, string $title, ?int $by): string
    {
        $fx = $this->functions->show($jd);
        if (collect($fx['functions'])->contains('key', $key)) {
            return $key;
        }
        $functions = array_map(fn ($f) => $f + ['requirements' => $f['requirements'] ?? []], $fx['functions']);
        $functions[] = ['key' => $key, 'title' => $title, 'department_key' => $fx['departments'][0]['key'] ?? null, 'activities' => [], 'requirements' => []];
        $this->functions->store($jd, $functions, $fx['departments'], $by);

        return $key;
    }

    private function assertAccess(Jobdomain $jd, ?string $key): void
    {
        if ($key !== null && ! collect($this->functions->accessRoles($jd))->contains('key', $key)) {
            throw ValidationException::withMessages(['access_role_key' => __('This access does not exist for this trade.')]);
        }
    }

    private function freeKey(Jobdomain $jd, string $key): string
    {
        $key = substr(preg_replace('/[^a-z0-9_]/', '', strtolower($key)) ?: 'role', 0, 56);
        $base = $key;
        for ($i = 2; JobdomainRole::where('jobdomain_id', $jd->id)->where('key', $key)->exists(); $i++) {
            $key = $base.'_'.$i;
        }

        return $key;
    }

    /** MF-5 — realtime : every open studio of this trade refreshes (non-blocking ; polling remains the fallback). */
    public static function broadcast(?Jobdomain $jd, string $action): void
    {
        try {
            app(\App\Core\Realtime\Contracts\RealtimePublisher::class)->publish(
                \App\Core\Realtime\EventEnvelope::domain('jobdomain.updated', null, ['jobdomain_id' => $jd?->id, 'action' => $action])
            );
        } catch (\Throwable) {
        }
    }
}
