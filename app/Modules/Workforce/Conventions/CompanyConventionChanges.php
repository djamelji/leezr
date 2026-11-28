<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Policies\CompanyPolicy;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\Services\WorkforceRuleResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-916 — the convention changes of ONE company, as it sees them, and its decisions. A company never sees internal
 * keys : each change has a plain title, the date it takes effect and what Leezr does about it :
 *  automatic            — applies by itself on its date (validated, not customised) — informative ;
 *  legal_review         — waits for the legal check ; meanwhile the former validated value keeps applying — informative ;
 *  company_confirmation — needs the company's decision (it customised the item, or new functions are proposed) ;
 *  preserved            — its signed contracts and history stay as they are — informative.
 * Accepting is the only path that writes, and only what was accepted : end the company's own setting from the date
 * (the convention value then applies), or create the proposed functions. Declining keeps everything. Both audited.
 */
final class CompanyConventionChanges
{
    public function list(Company $company): array
    {
        return ConventionChangeImpact::query()->where('company_id', $company->id)->orderByRaw("case status when 'proposed' then 0 else 1 end")
            ->orderByDesc('effective_from')->orderByDesc('id')->limit(200)->get()
            ->unique(fn ($i) => $i->item === 'contracts' ? 'contracts' : $i->id) // « your contracts stay unchanged » is said once
            ->values()
            ->map(function (ConventionChangeImpact $i) {
                [$kind, $ref] = array_pad(explode(':', $i->item, 2), 2, null);
                $key = $kind === 'provision' ? explode('|', (string) $ref)[0] : null;

                return ['id' => $i->id, 'kind' => $kind, 'title' => $this->title($kind, $key), 'treatment' => $i->treatment, 'status' => $i->status,
                    'effective_from' => $i->effective_from?->toDateString(), 'decidable' => in_array($i->treatment, ['company_confirmation', 'incompatible'], true) && $i->status === 'proposed',
                    'compliance' => isset($i->detail['compliance']) ? array_intersect_key((array) $i->detail['compliance'], array_flip(['compatible', 'company_value', 'applied_value', 'referential_value', 'reason'])) : null,
                    'applied_on' => $i->detail['applied_on'] ?? null,
                    'current' => $i->detail['current'] ?? null, 'proposed' => $i->detail['value_from_date'] ?? ($i->detail['proposed'] ?? null),
                    'functions' => $i->detail['functions'] ?? null, 'leave_types' => $i->detail['leave_types'] ?? null, 'preset_families' => $i->detail['preset_families'] ?? null, 'customised' => (bool) ($i->detail['customised_by_company'] ?? false),
                    'previous_value_kept' => (bool) ($i->detail['previous_value_kept'] ?? false), 'contracts' => $i->detail['current_contracts'] ?? null];
            })->all();
    }

    public function decide(Company $company, int $impactId, string $decision, ?int $actorId): array
    {
        return DB::transaction(function () use ($company, $impactId, $decision, $actorId) {
            $i = ConventionChangeImpact::query()->where('company_id', $company->id)->whereKey($impactId)->lockForUpdate()->firstOrFail();
            // ADR-921 : an incompatible own setting can only be brought back to the convention (never « kept » as compliant)
            if (! in_array($i->treatment, ['company_confirmation', 'incompatible'], true) || $i->status !== 'proposed' || ($i->treatment === 'incompatible' && $decision !== 'accept')) {
                throw ValidationException::withMessages(['decision' => __('conventions.changes.not_decidable')]);
            }
            $effects = $decision === 'accept' ? $this->apply($company, $i) : [];
            $i->update(['status' => $decision === 'accept' ? 'accepted' : 'declined', 'decided_by' => $actorId, 'decided_at' => now()]);
            app(AuditLogger::class)->logCompany($company->id, 'workforce.convention_change_decided', 'convention_change_impact', (string) $i->id,
                ['actorId' => $actorId, 'metadata' => ['decision' => $decision, 'item' => $i->item, 'effects' => $effects]]);
            // ADR-921 : the other pending items of the company are re-read (an own setting removed → they simply apply)
            $decision === 'accept' && app(ConventionPropagation::class)->run(null, $company->id);

            return ['status' => $i->status, 'effects' => $effects];
        });
    }

    private function apply(Company $company, ConventionChangeImpact $i): array
    {
        [$kind, $ref] = array_pad(explode(':', $i->item, 2), 2, null);
        if ($kind === 'functions') {
            $created = [];
            foreach ((array) ($i->detail['functions'] ?? []) as $f) {
                $role = JobRole::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'title' => mb_substr((string) $f['title'], 0, 255)],
                    ['source' => 'preset', 'preset_item_key' => mb_substr('convention:'.$ref.':'.\Illuminate\Support\Str::slug((string) $f['title']), 0, 191),
                        'metadata' => ['coefficient' => $f['coefficient'] ?? null, 'origin' => 'convention_classification', 'provenance' => 'inherited']]);
                $role->wasRecentlyCreated ? $created[] = $role->title : null;
            }

            return ['functions_created' => $created];
        }
        if ($kind === 'preset_families') {
            $applied = [];
            foreach ((array) ($i->detail['preset_families'] ?? []) as $pf) {
                $preset = \App\Core\Presets\PresetService::familyVersions($pf['kind'], $pf['family_key'])->firstWhere('version', $pf['version']);
                if ($preset && ! \App\Core\Presets\PresetApplication::where('company_id', $company->id)->where('family_key', $pf['family_key'])->exists()) {
                    \App\Core\Presets\PresetService::apply($company, $preset, null, 'user', null);
                    $applied[] = $pf['family_key'];
                }
            }

            return ['preset_families_applied' => $applied];
        }
        if ($kind === 'leave_types') {
            $created = [];
            foreach ((array) ($i->detail['leave_types'] ?? []) as $l) {
                $type = ConventionPresetApplier::leaveType($company, $l);
                $type->wasRecentlyCreated ? $created[] = $type->name : null;
            }

            return ['leave_types_created' => $created];
        }
        if ($kind === 'provision') {
            // ADR-921 : the own setting concerned is the one the compliance check found (a raised minimum can concern the
            // target), else the rule's own policy
            $resolver = app(WorkforceRuleResolver::class);
            $policy = isset($i->detail['compliance']['rule']) ? ($resolver->policyMap()[$i->detail['compliance']['rule']] ?? null)
                : ($resolver->conventionRuleMap()[explode('|', (string) $ref)[0]]['policy'] ?? null);
            $from = Carbon::parse($i->effective_from ?? now())->startOfDay();
            if ($from->lt(now()->startOfDay())) {
                $from = now()->startOfDay(); // never rewritten backwards : an own setting stops from today at the earliest
            }
            $ended = 0;
            foreach ($policy ? CompanyPolicy::withoutGlobalScopes()->where('company_id', $company->id)->forKey($policy)->where('source', 'admin_manual')
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $from))->get() : [] as $p) {
                // the company's own setting stops the day before the convention value takes effect (never rewritten backwards)
                $p->effective_from && $p->effective_from->gte($from) ? $p->delete() /* starts on/after that date : nothing to keep */ : $p->update(['effective_until' => $from->copy()->subDay()]);
                $ended++;
            }

            return ['company_settings_ended' => $ended];
        }

        return []; // e.g. the convention choice : the company confirms it where conventions are chosen
    }

    private function title(string $kind, ?string $key): string
    {
        if ($kind === 'provision' && $key) {
            $family = explode('.', $key)[0];
            $t = __('conventions.items.'.$family);

            return $t !== 'conventions.items.'.$family ? $t : __('conventions.items.other');
        }
        $t = __('conventions.kinds.'.$kind);

        return $t !== 'conventions.kinds.'.$kind ? $t : __('conventions.items.other');
    }
}
