<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Presets\PresetApplication;
use App\Core\Presets\PresetService;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\LeaveType;
use Illuminate\Support\Facades\DB;

/**
 * ADR-918 (O5 / O8) — what a company receives from its CONFIRMED convention, read from the single configuration
 * resolver (ADR-915) for each professional category, within its sub-sector :
 *  - functions of the VALIDATED classification (job roles with their coefficient) ;
 *  - family-event absence types of the VALIDATED provisions (days per category kept as conventional reference) ;
 *  - preset families recommended for that convention (conditional JobDomain links, applied by the existing engine).
 * Working time, rest, overtime thresholds, notice and contract templates need no copy : the engines read them at their
 * date. Nothing unvalidated, nothing of another sub-sector, no module activated.
 *
 *  mode « create »  : the new company receives them (one transaction, idempotent, recorded, audited) ;
 *  mode « suggest » : an existing company is only PROPOSED what it lacks (company decisions, ADR-916) — nothing written.
 */
final class ConventionPresetApplier
{
    public function __construct(private readonly CompanyConfigurationResolver $resolver) {}

    /** @return array{functions: list<array>, leave_types: list<array>, preset_families: list<array>, to_verify: int, scope_required: bool} */
    public function plan(Company $company): array
    {
        $convId = $company->default_convention_collective_id ? (int) $company->default_convention_collective_id : null;
        if ($convId === null || $company->convention_confirmed_at === null) {
            return ['functions' => [], 'leave_types' => [], 'preset_families' => [], 'to_verify' => 0, 'scope_required' => false];
        }
        $categories = ConventionCategory::query()->where('convention_collective_id', $convId)->whereNull('archived_at')->pluck('key')->prepend(null)->unique()->values();
        $functions = $leave = [];
        $toVerify = [];
        $families = [];
        $scopeRequired = false;
        foreach ($categories as $cat) {
            $c = $this->resolver->resolve(['company' => $company, 'category' => $cat]);
            foreach ($c['convention_functions'] as $f) {
                $functions[$f['title']] ??= ['title' => $f['title'], 'coefficient' => $f['coefficient'], 'categories' => []];
                $cat && $functions[$f['title']]['categories'][] = $cat;
            }
            foreach (($c['provisions']['leave'] ?? []) as $p) {
                if ($p['rule_key'] !== 'exceptional_leave' || ! str_starts_with($p['status'], 'applicable')) {
                    continue;
                }
                foreach ((array) ($p['value']['events'] ?? []) as $e) {
                    $key = (string) ($e['event'] ?? '');
                    $leave[$key] ??= ['event' => $key, 'label' => (string) $e['label'], 'unit' => $p['value']['unit'] ?? 'days', 'days' => [], 'reference' => $p['reference']];
                    $leave[$key]['days'][$cat ?? 'all'][] = ['days' => (int) $e['days'], 'min_seniority_months' => (int) ($e['min_seniority_months'] ?? 0)];
                }
            }
            foreach ($c['blocked'] as $b) {
                $toVerify[$b['section'].'|'.$b['item']] = true;
                $scopeRequired = $scopeRequired || $b['reason'] === 'scope_unknown';
            }
            foreach ($c['preset_families'] as $pf) {
                if (! empty($pf['because']['convention']) && $pf['usable']) {
                    $families[$pf['kind'].'|'.$pf['family_key']] = $pf;
                }
            }
        }

        return ['functions' => array_values($functions), 'leave_types' => array_values($leave), 'preset_families' => array_values($families),
            'to_verify' => count($toVerify), 'scope_required' => $scopeRequired && ! $company->convention_scope];
    }

    public function apply(Company $company, string $mode, ?int $actorId): array
    {
        $plan = $this->plan($company);
        if ($mode === 'suggest') {
            return $this->suggest($company, $plan);
        }

        return DB::transaction(function () use ($company, $plan, $actorId) {
            $created = ['functions' => [], 'leave_types' => [], 'preset_families' => [], 'deferred_preset_families' => []];
            foreach ($plan['functions'] as $f) {
                $role = JobRole::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'title' => mb_substr($f['title'], 0, 255)],
                    ['source' => 'preset', 'preset_item_key' => mb_substr('convention:'.$company->default_convention_collective_id.':'.\Illuminate\Support\Str::slug($f['title']), 0, 191),
                        'metadata' => ['coefficient' => $f['coefficient'], 'categories' => $f['categories'], 'origin' => 'convention_classification', 'provenance' => 'inherited']]);
                $role->wasRecentlyCreated && $created['functions'][] = $role->title;
            }
            foreach ($plan['leave_types'] as $l) {
                $type = self::leaveType($company, $l);
                $type->wasRecentlyCreated && $created['leave_types'][] = $type->name;
            }
            foreach ($plan['preset_families'] as $pf) {
                $preset = PresetService::familyVersions($pf['kind'], $pf['family_key'])->firstWhere('version', $pf['version']);
                if ($preset && ! PresetApplication::where('company_id', $company->id)->where('family_key', $pf['family_key'])->exists()) {
                    try {
                        PresetService::apply($company, $preset, null, 'system', null);
                        $created['preset_families'][] = $pf['family_key'];
                    } catch (\Illuminate\Validation\ValidationException) {
                        // needs a module the company has not (yet) : kept for later — proposed when the module is activated
                        $created['deferred_preset_families'][] = $pf['family_key'];
                    }
                }
            }
            PresetApplication::create(['company_id' => $company->id, 'kind' => 'convention', 'family_key' => 'convention:'.$company->default_convention_collective_id,
                'preset_key' => 'convention:'.$company->default_convention_collective_id.($company->convention_scope ? '@'.$company->convention_scope : ''), 'preset_version' => 1,
                'selection' => null, 'summary' => $created + ['to_verify' => $plan['to_verify']], 'applied_by_type' => $actorId ? 'user' : 'system', 'applied_by' => $actorId]);
            app(AuditLogger::class)->logCompany($company->id, 'workforce.convention_presets_applied', 'company', (string) $company->id,
                ['actorId' => $actorId, 'metadata' => $created + ['to_verify' => $plan['to_verify']]]);

            return $created + ['to_verify' => $plan['to_verify'], 'scope_required' => $plan['scope_required']];
        });
    }

    /** one family-event absence type of the convention (its conventional days kept as reference, its policy to confirm) */
    public static function leaveType(Company $company, array $l): LeaveType
    {
        return LeaveType::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'code' => mb_substr('conv_'.$l['event'], 0, 50)],
            ['name' => mb_substr(mb_strtoupper(mb_substr($l['label'], 0, 1)).mb_substr($l['label'], 1), 0, 255), 'category' => 'family_event', 'counting_unit' => 'days',
                'durations' => ['full', 'multi'], 'accrual_mode' => LeaveType::ACCRUAL_NONE, 'requires_approval' => true, 'is_paid' => true, 'enabled' => true,
                'market_key' => $company->market_key, 'metadata' => ['conventional_days' => $l['days'], 'unit' => $l['unit'], 'reference' => $l['reference'], 'origin' => 'convention', 'provenance' => 'inherited']]);
    }

    /** O8 — an existing company is proposed what it lacks ; its decision (accept / decline) goes through ADR-916 */
    private function suggest(Company $company, array $plan): array
    {
        $haveRoles = JobRole::withoutGlobalScopes()->where('company_id', $company->id)->pluck('title')->map(fn ($t) => mb_strtolower(trim($t)))->all();
        $haveLeave = LeaveType::withoutGlobalScopes()->where('company_id', $company->id)->pluck('code')->all();
        $functions = array_values(array_filter($plan['functions'], fn ($f) => ! in_array(mb_strtolower($f['title']), $haveRoles, true)));
        $leave = array_values(array_filter($plan['leave_types'], fn ($l) => ! in_array(mb_substr('conv_'.$l['event'], 0, 50), $haveLeave, true)));
        // preset families of the convention not applied yet, whose modules are NOW active
        $families = array_values(array_filter($plan['preset_families'], function ($pf) use ($company) {
            $preset = PresetService::familyVersions($pf['kind'], $pf['family_key'])->firstWhere('version', $pf['version']);

            return $preset && ! PresetApplication::where('company_id', $company->id)->where('family_key', $pf['family_key'])->exists() && PresetService::missingModules($company, $preset) === [];
        }));
        $pending = ConventionChangeImpact::query()->where('company_id', $company->id)->where('status', 'proposed')->pluck('item')->all();
        $functions = in_array('functions:align', $pending, true) ? [] : $functions; // never the same proposal twice
        $leave = in_array('leave_types:align', $pending, true) ? [] : $leave;
        $families = in_array('preset_families:align', $pending, true) ? [] : $families;
        if ($functions === [] && $leave === [] && $families === []) {
            return ['suggested' => 0];
        }
        $change = ConventionChange::create(['convention_collective_id' => $company->default_convention_collective_id, 'kind' => 'alignment',
            'effective_from' => now()->toDateString(), 'after' => ['company_id' => $company->id, 'scope' => $company->convention_scope], 'status' => 'analysed']);
        $n = 0;
        foreach (['functions' => $functions, 'leave_types' => $leave, 'preset_families' => $families] as $kind => $items) {
            if ($items !== []) {
                ConventionChangeImpact::create(['convention_change_id' => $change->id, 'company_id' => $company->id, 'item' => $kind.':align', 'treatment' => 'company_confirmation',
                    'effective_from' => now()->toDateString(), 'detail' => [$kind => $items, 'origin' => 'alignment'], 'status' => 'proposed']);
                $n++;
            }
        }

        return ['suggested' => $n];
    }
}
