<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;

/**
 * ADR-915 / ADR-916 — the single entry of a provision coming from outside (source sync or extraction) into the shared
 * convention rules. Never validates : a new provision is DRAFT (sync) or TO_REVIEW (submitted to the legal review) ;
 * a VALIDATED provision is never modified — a different value is recorded as a change held for review.
 *
 * @return array{outcome: string, rule: ?ConventionCollectiveRule, change: ?ConventionChange}
 */
final class ProvisionSubmission
{
    public static function submit(ConventionCollective $cc, array $p, string $source, ?int $runId, string $status = RuleReviewStatus::DRAFT): array
    {
        if (empty($p['rule_key']) || empty($p['domain']) || empty($p['rule_type']) || empty($p['effective_from']) || empty($p['reference']) || ! isset($p['value'])) {
            return ['outcome' => 'rejected_invalid', 'rule' => null, 'change' => null];
        }
        $popKey = ConventionCollectiveRule::populationKey($p['population'] ?? null);
        $row = ConventionCollectiveRule::where('convention_collective_id', $cc->id)->where('domain', $p['domain'])->where('rule_type', $p['rule_type'])
            ->where('rule_key', $p['rule_key'])->where('population_key', $popKey)->whereDate('effective_from', $p['effective_from'])->lockForUpdate()->first();
        $change = fn (string $kind, ConventionCollectiveRule $r, ?array $before, array $after) => ConventionChange::create(['convention_collective_id' => $cc->id,
            'convention_collective_rule_id' => $r->id, 'sync_run_id' => $runId, 'kind' => $kind, 'rule_key' => $r->rule_key, 'population_key' => $r->population_key,
            'effective_from' => $p['effective_from'], 'before' => $before, 'after' => $after, 'status' => 'open']);

        if (! $row) {
            $row = ConventionCollectiveRule::create(['convention_collective_id' => $cc->id, 'domain' => $p['domain'], 'rule_type' => $p['rule_type'], 'rule_key' => $p['rule_key'],
                'value' => (array) $p['value'], 'population' => $p['population'] ?? null, 'annex' => $p['annex'] ?? null, 'effective_from' => $p['effective_from'],
                'effective_until' => $p['effective_until'] ?? null, 'override_mode' => $p['override_mode'] ?? 'replace', 'source' => mb_substr($source, 0, 100),
                'reference' => mb_substr((string) $p['reference'], 0, 500), 'review_status' => $status]);

            return ['outcome' => 'submitted', 'rule' => $row, 'change' => $change('rule_added', $row, null, ['value' => $row->value, 'reference' => $row->reference])];
        }
        // ADR-921 — abrogation / replacement : the official source ends a provision (new or changed end date). A validated
        // provision keeps applying until the legal review (held) ; an unvalidated one is simply dated.
        $until = $p['effective_until'] ?? null;
        if (array_key_exists('effective_until', $p) && (string) $until !== (string) $row->effective_until?->toDateString()) {
            $before = ['effective_until' => $row->effective_until?->toDateString(), 'review_status' => $row->effectiveReviewStatus()];
            if ($row->effectiveReviewStatus() === RuleReviewStatus::VALIDATED) {
                return ['outcome' => 'held_for_review', 'rule' => $row, 'change' => $change('rule_ended', $row, $before, ['effective_until' => $until, 'held' => 'validated_value_kept'])];
            }
            $row->update(['effective_until' => $until]);

            return ['outcome' => 'submitted', 'rule' => $row, 'change' => $change('rule_ended', $row, $before, ['effective_until' => $until])];
        }
        if (self::canon((array) $row->value) === self::canon((array) $p['value'])) {
            return ['outcome' => 'unchanged', 'rule' => $row, 'change' => null];
        }
        $before = ['value' => $row->value, 'review_status' => $row->effectiveReviewStatus(), 'reference' => $row->reference];
        $after = ['value' => (array) $p['value'], 'reference' => (string) $p['reference']];
        if ($row->effectiveReviewStatus() === RuleReviewStatus::VALIDATED) {
            return ['outcome' => 'held_for_review', 'rule' => $row, 'change' => $change('rule_changed', $row, $before, $after + ['held' => 'validated_value_kept'])];
        }
        $row->update(['value' => (array) $p['value'], 'reference' => mb_substr((string) $p['reference'], 0, 500), 'source' => mb_substr($source, 0, 100), 'review_status' => $status]);

        return ['outcome' => 'submitted', 'rule' => $row, 'change' => $change('rule_changed', $row, $before, $after)];
    }

    public static function canon(mixed $v): string
    {
        if (is_array($v)) {
            array_is_list($v) ? null : ksort($v);

            return json_encode(array_map(fn ($x) => is_array($x) ? json_decode(self::canon($x), true) : $x, $v));
        }

        return json_encode($v);
    }
}
