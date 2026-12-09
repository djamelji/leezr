<?php

namespace App\Modules\Platform\Markets\Rules;

use App\Core\Markets\MarketRuleSet;
use App\Core\Workforce\ConventionCollectiveRule;
use Illuminate\Support\Collection;

/**
 * ADR-958 — READ-ONLY anomalies shown to the legal reviewer next to the rule they concern.
 * Nothing is corrected, validated or hidden : each anomaly carries its reason, the references involved and what to check.
 *  - references_disagree : two references that state the SAME legal quantity (different keys, read by different engines)
 *    give different values on the same date ;
 *  - traceability : a version without an official article identifier (LEGIARTI / KALIARTI) or dated with the placeholder
 *    2000-01-01 — insufficient traceability to examine, not an invalid rule ;
 *  - grid_below_minimum : a conventional wage grid IN FORCE TODAY for its population has steps below the legal minimum
 *    wage in force today (same date) — a more recent grid is probably missing ;
 *  - grid_structure : a grid row whose amounts span more than ×3 (two units read as one series) — not compared, to check.
 */
final class RuleReviewAnomalies
{
    /** References that state the same legal quantity : [domain, rule_key, value path]. Market-agnostic concepts, no country test. */
    public const SAME_QUANTITY = [
        'min_wage_hourly' => [['workforce', 'min_wage_hourly_cents', 'amount'], ['workforce_payroll', 'smic_horaire_cents', 'amount']],
    ];

    public const PLACEHOLDER_DATE = '2000-01-01';

    /** @return array<int, list<array{type: string, message: string, references: list<string>, check: string}>> keyed by market rule version id */
    public static function forMarket(string $marketKey, $date = null): array
    {
        $date = ($date ?? now())->toDateString();
        $rows = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', $marketKey)->get();
        $out = [];
        foreach ($rows as $r) {
            if (self::untraced($r->reference, $r->value) || $r->effective_from?->toDateString() === self::PLACEHOLDER_DATE) {
                $out[$r->id][] = ['type' => 'traceability', 'message' => __('market_rules.anomaly_traceability', ['date' => $r->effective_from?->toDateString()]),
                    'references' => [$r->domain.'.'.$r->rule_key.' #'.$r->id], 'check' => __('market_rules.anomaly_traceability_check')];
            }
        }
        foreach (self::SAME_QUANTITY as $quantity => $refs) {
            $found = collect($refs)->map(function ($ref) use ($rows, $date) {
                [$domain, $key, $path] = $ref;
                $v = self::inForce($rows->filter(fn ($r) => $r->domain === $domain && $r->rule_key === $key && ($r->scope ?? MarketRuleSet::NATIONAL) === MarketRuleSet::NATIONAL), $date);

                return $v ? ['row' => $v, 'amount' => data_get($v->value, $path), 'currency' => data_get($v->value, 'currency')] : null;
            })->filter();
            // comparable only within one Market, its national scope, the same date AND the same unit (currency) — otherwise silent
            if ($found->count() > 1 && $found->pluck('currency')->unique()->count() === 1 && $found->pluck('amount')->unique()->count() > 1) {
                $labels = $found->map(fn ($f) => $f['row']->domain.'.'.$f['row']->rule_key.' = '.$f['amount'].' (#'.$f['row']->id.')')->values()->all();
                foreach ($found as $f) {
                    $out[$f['row']->id][] = ['type' => 'references_disagree', 'message' => __('market_rules.anomaly_references_disagree', ['date' => $date, 'quantity' => __("market_rules.anomaly_quantity_$quantity")]),
                        'references' => $labels, 'check' => __('market_rules.anomaly_references_disagree_check'),
                        'links' => $found->filter(fn ($o) => $o['row']->id !== $f['row']->id)->map(fn ($o) => $o['row']->rule_key)->values()->all()];
                }
            }
        }

        return $out;
    }

    /** @return array<int, list<array{type: string, message: string, references: list<string>, check: string}>> keyed by convention rule id */
    public static function forConvention(int $conventionId, string $marketKey, $date = null): array
    {
        $date = ($date ?? now())->toDateString();
        $rules = ConventionCollectiveRule::query()->where('convention_collective_id', $conventionId)->get();
        $market = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', $marketKey)->get();
        $minWage = self::inForce($market->filter(fn ($r) => $r->domain === 'workforce' && $r->rule_key === 'min_wage_hourly_cents' && ($r->scope ?? MarketRuleSet::NATIONAL) === MarketRuleSet::NATIONAL), $date);
        $weekly = self::inForce($market->filter(fn ($r) => $r->domain === 'workforce' && $r->rule_key === 'weekly_hours_legal' && ($r->scope ?? MarketRuleSet::NATIONAL) === MarketRuleSet::NATIONAL), $date);
        $out = [];
        foreach ($rules as $r) {
            if (self::untraced($r->reference, $r->value)) {
                $out[$r->id][] = ['type' => 'traceability', 'message' => __('market_rules.anomaly_traceability', ['date' => $r->effective_from?->toDateString()]),
                    'references' => [$r->rule_key.' #'.$r->id], 'check' => __('market_rules.anomaly_traceability_check')];
            }
        }
        $hourly = $minWage ? ((int) data_get($minWage->value, 'amount')) / 100 : null;
        $hours = (float) (data_get($weekly?->value, 'amount') ?: 0);
        if ($hourly) {
            // the grid in force today for each (rule_key, population) : the latest version that has started and not ended
            $current = $rules->filter(fn ($r) => str_starts_with($r->rule_key, 'salary_minimum') && in_array(data_get($r->value, 'kind'), ['hourly', 'monthly', 'annual'], true))
                ->groupBy(fn ($r) => $r->rule_key.'|'.$r->population_key)->map(fn ($g) => self::inForce($g, $date))->filter();
            foreach ($current as $r) {
                $kind = data_get($r->value, 'kind');
                $floor = match ($kind) { 'hourly' => $hourly, 'monthly' => $hours ? $hourly * $hours * 52 / 12 : null, 'annual' => $hours ? $hourly * $hours * 52 : null };
                if (! $floor) {
                    continue;
                }
                // a row whose amounts span more than ×3 mixes two units (e.g. annual and monthly read as one series) : structure to check, not compared
                $rows = collect(data_get($r->value, 'rows', []));
                $mixed = $rows->filter(function ($row) {
                    $n = collect($row['amounts'] ?? [])->filter(fn ($a) => is_numeric($a) && (float) $a > 0)->map(fn ($a) => (float) $a);

                    return $n->count() > 1 && $n->max() / $n->min() > 3;
                });
                if ($mixed->isNotEmpty()) {
                    $out[$r->id][] = ['type' => 'grid_structure', 'message' => __('market_rules.anomaly_grid_structure', ['n' => $mixed->count(), 'total' => $rows->count()]),
                        'references' => [$r->rule_key.' ('.$r->population_key.') #'.$r->id], 'check' => __('market_rules.anomaly_grid_structure_check')];
                }
                $below = $rows->diffKeys($mixed)->filter(fn ($row) => collect($row['amounts'] ?? [])->filter(fn ($a) => is_numeric($a) && (float) $a + 0.001 < $floor)->isNotEmpty());
                if ($below->isEmpty()) {
                    continue;
                }
                $out[$r->id][] = ['type' => 'grid_below_minimum', 'message' => __('market_rules.anomaly_grid_below_minimum', ['n' => $below->count(), 'total' => count(data_get($r->value, 'rows', [])),
                    'from' => $r->effective_from?->toDateString(), 'date' => $date, 'floor' => number_format($floor, 2, ',', ' ')]),
                    'references' => array_values(array_filter([$r->rule_key.' ('.$r->population_key.') #'.$r->id, 'workforce.min_wage_hourly_cents = '.data_get($minWage->value, 'amount').' (#'.$minWage->id.', '.$minWage->effectiveReviewStatus().')',
                        $kind !== 'hourly' && $weekly ? 'workforce.weekly_hours_legal = '.$hours.' (#'.$weekly->id.')' : null])),
                    'check' => __('market_rules.anomaly_grid_below_minimum_check')];
            }
        }

        return $out;
    }

    private static function inForce(Collection $versions, string $date)
    {
        return $versions->filter(fn ($v) => $v->effective_from && $v->effective_from->toDateString() <= $date && (! $v->effective_until || $v->effective_until->toDateString() >= $date))
            ->sortByDesc(fn ($v) => $v->effective_from->toDateString().'|'.str_pad((string) $v->id, 10, '0', STR_PAD_LEFT))->first();
    }

    private static function untraced(?string $reference, $value): bool
    {
        if (RuleAutoValidator::modelProof($value) !== null) { // ADR-960.1 : read from an official machine-readable model, hashed
            return false;
        }
        $haystack = (string) $reference.' '.json_encode(data_get($value, '_legal'));

        return ! preg_match('/(LEGI|KALI|JORF)(ARTI|TEXT)\d+/', $haystack);
    }
}
