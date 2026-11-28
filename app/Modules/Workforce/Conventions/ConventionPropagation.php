<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Audit\AuditLogger;
use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\LeaveType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ADR-921 — what a VALIDATED convention change does to each company once it reaches its effective date.
 *  - inherited value (no company override) : nothing to write — the dated engine reads the referential ; the impact is
 *    recorded `applied` (trace : date, applied value, audit). No confirmation is ever asked.
 *  - inherited copies (functions of a classification, conventional absence types the company kept as they were) :
 *    updated / completed automatically ; a copy the company edited is `overridden` and kept.
 *  - overridden value : kept. Still compliant → a proposal (keep / adopt). Incompatible at the date → `incompatible`
 *    (priority decision, never shown compliant ; the engine applies its protection meanwhile).
 * Idempotent : an impact is applied once ; re-running changes nothing. Contracts, closed periods, payroll, balances : never touched.
 */
final class ConventionPropagation
{
    /** set while copies are written by the propagation : the provenance observer must not turn them « overridden » */
    public static bool $applying = false;

    public function __construct(private readonly ConventionCompliance $compliance) {}

    /** @return array{applied: int, copies: int, incompatible: int, proposals: int, unchanged: int} */
    public function run(?Carbon $date = null, ?int $companyId = null): array
    {
        $date = ($date ?? now())->copy()->startOfDay();
        $stats = ['applied' => 0, 'copies' => 0, 'incompatible' => 0, 'proposals' => 0, 'unchanged' => 0];
        ConventionChangeImpact::query()->whereNotNull('company_id')->when($companyId, fn ($q) => $q->where('company_id', $companyId))->where('status', 'proposed')
            ->whereIn('treatment', ['automatic', 'company_confirmation', 'incompatible'])
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $date))
            ->orderBy('id')->each(function (ConventionChangeImpact $i) use ($date, &$stats) {
                $company = Company::find($i->company_id);
                if (! $company) {
                    return;
                }
                $key = DB::transaction(fn () => $this->one($company, $i, $date));
                $stats[$key]++;
            });

        return $stats;
    }

    private function one(Company $company, ConventionChangeImpact $i, Carbon $date): string
    {
        $rule = $this->ruleOf($i);
        // a rule-backed setting : provenance and compliance are re-read AT THE DATE (the company may have reverted meanwhile)
        if ($rule && str_starts_with($i->item, 'provision:')) {
            $check = $this->compliance->check($company, $rule->rule_key, $date);
            if ($check && $check['provenance'] === 'overridden') {
                $treatment = $check['compatible'] ? 'company_confirmation' : 'incompatible';
                if ($i->treatment === $treatment) {
                    return 'unchanged';
                }
                $i->update(['treatment' => $treatment, 'detail' => array_merge((array) $i->detail, ['compliance' => $check, 'checked_on' => $date->toDateString()])]);
                $this->audit($company, 'workforce.convention_customisation_checked', $i, ['compatible' => $check['compatible'], 'reason' => $check['reason']]);

                return $check['compatible'] ? 'proposals' : 'incompatible';
            }
            if ($i->treatment !== 'automatic' && $check) {
                $i->treatment = 'automatic'; // the override was removed : the referential applies again, nothing to decide
            }

            return $this->applied($company, $i, $date, ['applied_value' => $check['applied_value'] ?? null, 'source' => $check['source'] ?? 'convention']);
        }
        if ($i->treatment !== 'automatic') {
            return 'unchanged'; // a proposal without a rule (alignment, convention choice) : the company decides
        }
        if (str_starts_with($i->item, 'functions:') && $rule) {
            return $this->applied($company, $i, $date, ['functions' => $this->functions($company, $rule)], 'copies');
        }
        if ($rule && $rule->rule_key === 'exceptional_leave') {
            return $this->applied($company, $i, $date, ['leave_types' => $this->leaveTypes($company, $rule)], 'copies');
        }

        return $this->applied($company, $i, $date, []);
    }

    private function applied(Company $company, ConventionChangeImpact $i, Carbon $date, array $trace, string $stat = 'applied'): string
    {
        $i->forceFill(['status' => 'applied', 'decided_at' => now(), 'detail' => array_merge((array) $i->detail, ['applied_on' => $date->toDateString()] + $trace)])->save();
        $this->audit($company, 'workforce.convention_change_applied', $i, $trace);

        return $stat;
    }

    /** inherited functions of the classification : coefficients follow, new jobs are added ; an edited function is kept */
    private function functions(Company $company, ConventionCollectiveRule $rule): array
    {
        $done = ['updated' => [], 'added' => []];
        self::$applying = true;
        try {
            $roles = JobRole::withoutGlobalScopes()->where('company_id', $company->id)->get();
            foreach (collect($rule->value['levels'] ?? []) as $level) {
                foreach ((array) ($level['jobs'] ?? []) as $job) {
                    $role = $roles->first(fn ($r) => mb_strtolower(trim($r->title)) === mb_strtolower(trim($job)));
                    $meta = (array) ($role?->metadata ?? []);
                    // explicit provenance only : a copy made before provenance was recorded is never rewritten (it is proposed instead)
                    if ($role && ($meta['origin'] ?? null) === 'convention_classification' && ($meta['provenance'] ?? null) === 'inherited' && ($meta['coefficient'] ?? null) !== $level['coefficient']) {
                        $role->forceFill(['metadata' => array_merge($meta, ['coefficient' => $level['coefficient'], 'rule_id' => $rule->id])])->save();
                        $done['updated'][] = $role->title;
                    } elseif (! $role) {
                        JobRole::withoutGlobalScopes()->create(['company_id' => $company->id, 'title' => mb_substr($job, 0, 255), 'source' => 'preset',
                            'preset_item_key' => mb_substr('convention:'.$rule->convention_collective_id.':'.\Illuminate\Support\Str::slug($job), 0, 191),
                            'metadata' => ['coefficient' => $level['coefficient'], 'categories' => $rule->population['categories'] ?? [], 'origin' => 'convention_classification',
                                'provenance' => 'inherited', 'rule_id' => $rule->id]]);
                        $done['added'][] = $job;
                    }
                }
            }
        } finally {
            self::$applying = false;
        }

        return $done;
    }

    /** inherited conventional absence types : the conventional days follow ; new events are added ; an edited type is kept */
    private function leaveTypes(Company $company, ConventionCollectiveRule $rule): array
    {
        $done = ['updated' => [], 'added' => []];
        $cat = $rule->population['categories'][0] ?? 'all';
        // only a company that took its convention's absence types inherits them (it never receives what it did not adopt)
        if (! LeaveType::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'like', 'conv\\_%')->get()->contains(fn ($t) => ($t->metadata['provenance'] ?? null) === 'inherited')) {
            return $done;
        }
        self::$applying = true;
        try {
            foreach ((array) ($rule->value['events'] ?? []) as $e) {
                $code = mb_substr('conv_'.($e['event'] ?? ''), 0, 50);
                $type = LeaveType::withoutGlobalScopes()->where('company_id', $company->id)->where('code', $code)->first();
                $days = [$cat => [['days' => (int) $e['days'], 'min_seniority_months' => (int) ($e['min_seniority_months'] ?? 0)]]];
                if (! $type) {
                    ConventionPresetApplier::leaveType($company, ['event' => $e['event'], 'label' => (string) $e['label'], 'unit' => $rule->value['unit'] ?? 'days', 'days' => $days, 'reference' => $rule->reference]);
                    $done['added'][] = $e['label'];

                    continue;
                }
                $meta = (array) $type->metadata;
                if (($meta['provenance'] ?? null) === 'inherited' && ($meta['conventional_days'][$cat] ?? null) != $days[$cat]) {
                    $type->forceFill(['metadata' => array_merge($meta, ['conventional_days' => array_merge((array) ($meta['conventional_days'] ?? []), $days), 'reference' => $rule->reference, 'rule_id' => $rule->id])])->save();
                    $done['updated'][] = $type->name;
                }
            }
        } finally {
            self::$applying = false;
        }

        return $done;
    }

    private function ruleOf(ConventionChangeImpact $i): ?ConventionCollectiveRule
    {
        $id = ConventionChange::query()->whereKey($i->convention_change_id)->value('convention_collective_rule_id');

        return $id ? ConventionCollectiveRule::find($id) : null;
    }

    private function audit(Company $company, string $action, ConventionChangeImpact $i, array $meta): void
    {
        app(AuditLogger::class)->logCompany($company->id, $action, 'convention_change_impact', (string) $i->id, ['metadata' => ['item' => $i->item] + $meta]);
    }
}
