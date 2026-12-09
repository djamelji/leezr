<?php

namespace App\Modules\Platform\Markets\Law;

use App\Core\Audit\AuditLogger;
use App\Core\Markets\MarketRuleSet;
use App\Core\Rules\RuleReviewStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Yaml\Yaml;

/**
 * ADR-960.1 — feeds a Market's social parameters (minimum wage, social security ceiling…) from its official
 * machine-readable model (config `regulatory.social_model.{market}` : data, never a market named in code). Every dated
 * step of the model is a Leezr version carrying its proof (publisher, url, rule read, sha256 of the file, fetch date) ;
 * then the automatic validation (ADR-960) applies what passes its proofs.
 *  - a step already carried with the same value → nothing written ;
 *  - a step at a date where an UNREVIEWED version holds another value (hand-written, never reviewed) → that version
 *    takes the official value (before / after audited) ;
 *  - a step at a date where a HUMAN-reviewed version holds another value → a conflict, said, nothing written.
 */
final class SocialModelSync
{
    /** @return array{created: int, updated: int, unchanged: int, conflicts: list<array>, steps: list<array>, simulated: bool, sha256?: string} */
    public function run(string $market, bool $simulate = false, ?string $content = null): array
    {
        $cfg = config("regulatory.social_model.$market");
        if (! $cfg) {
            return ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'conflicts' => [], 'steps' => [], 'simulated' => $simulate, 'error' => 'no_social_model'];
        }
        $content ??= Http::timeout(30)->retry(2, 500)->get($cfg['url'])->throw()->body();
        $sha = hash('sha256', $content);
        $doc = Yaml::parse($content);
        $out = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'conflicts' => [], 'steps' => [], 'simulated' => $simulate, 'sha256' => $sha];
        foreach ($cfg['rules'] as $map) {
            foreach (self::steps($doc, $map) as [$from, $amount]) {
                if ($from < ($cfg['since'] ?? '0000')) {
                    continue;
                }
                $value = $map['value'] + ['amount' => (int) round($amount * 100), '_source' => ['publisher' => $cfg['publisher'], 'url' => $cfg['url'], 'rule' => $map['rule'].(isset($map['child']) ? ' . '.$map['child'] : ''),
                    'unit' => $map['unit'], 'read' => $amount, 'sha256' => $sha, 'fetched_at' => now()->toDateString()]];
                $out['steps'][] = ['rule' => $map['domain'].'.'.$map['rule_key'], 'from' => $from, 'amount' => $value['amount'], 'outcome' => $this->apply($market, $map, $from, $value, $simulate, $out)];
            }
        }

        return $out;
    }

    /** @return list<array{0: string, 1: float}> [effective_from (Y-m-d), amount in the model's unit] */
    public static function steps(array $doc, array $map): array
    {
        $node = $doc[$map['rule']] ?? null;
        if (isset($map['child'])) {
            $node = $node['avec'][$map['child']] ?? null;
        }
        $variations = (array) ($node['variations'] ?? []);
        if (isset($map['branch'])) { // the national branch of a territorial split (« sinon »)
            $variations = (array) (collect($variations)->first(fn ($v) => array_key_exists($map['branch'], (array) $v))[$map['branch']]['variations'] ?? []);
        }
        $steps = [];
        $previousUpper = null;
        foreach ($variations as $v) {
            $amount = self::amount($v['alors'] ?? $v['sinon'] ?? null, $map['unit']);
            if ($amount === null) {
                continue;
            }
            $cond = (string) ($v['si'] ?? '');
            if (preg_match('/date\s*>=\s*([\d\/]+)/u', $cond, $m)) {          // « from » form, newest first
                $steps[] = [self::date($m[1]), $amount];
            } elseif (preg_match('/date\s*<\s*([\d\/]+)/u', $cond, $m)) {    // « until » form, oldest first
                if ($previousUpper !== null) {
                    $steps[] = [$previousUpper, $amount];
                }
                $previousUpper = self::date($m[1]);
            } elseif (array_key_exists('sinon', $v) && $previousUpper !== null) {
                $steps[] = [$previousUpper, $amount];
            }
        }
        usort($steps, fn ($a, $b) => strcmp($a[0], $b[0]));

        return $steps;
    }

    private static function amount(mixed $expr, string $unit): ?float
    {
        return is_string($expr) && preg_match('/^\s*([\d.]+)\s*'.preg_quote($unit, '/').'\s*$/u', $expr, $m) ? (float) $m[1] : null;
    }

    /** « 12/2026 » → 2026-12-01 ; « 01/08/2022 » → 2022-08-01 */
    private static function date(string $d): string
    {
        $p = explode('/', $d);

        return count($p) === 3 ? sprintf('%04d-%02d-%02d', $p[2], $p[1], $p[0]) : sprintf('%04d-%02d-01', $p[1], $p[0]);
    }

    private function apply(string $market, array $map, string $from, array $value, bool $simulate, array &$out): string
    {
        $row = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', $market)->where('domain', $map['domain'])
            ->where('rule_key', $map['rule_key'])->where('scope', MarketRuleSet::NATIONAL)->whereDate('effective_from', $from)->first();
        if ($row && (int) data_get($row->value, 'amount') === $value['amount'] && data_get($row->value, '_source.sha256')) {
            $out['unchanged']++;

            return 'unchanged';
        }
        if ($row && $row->legal_reviewed_by !== null) {
            $out['conflicts'][] = ['rule' => $map['domain'].'.'.$map['rule_key'], 'from' => $from, 'carried' => data_get($row->value, 'amount'), 'official' => $value['amount']];

            return 'conflict';
        }
        if ($simulate) {
            $row ? $out['updated']++ : $out['created']++;

            return $row ? 'to_update' : 'to_create';
        }
        $reference = $value['_source']['publisher'].' — '.$value['_source']['rule'];
        DB::transaction(function () use ($row, $market, $map, $from, $value, $reference, &$out) {
            if ($row) {
                $before = ['value' => $row->value, 'source' => $row->source, 'reference' => $row->reference, 'review_status' => $row->review_status];
                $row->forceFill(['value' => $value, 'source' => 'official_model', 'reference' => $reference, 'review_status' => RuleReviewStatus::TO_REVIEW, 'reviewed_value' => null,
                    'review_origin' => null, 'review_evidence' => null])->save();
                app(AuditLogger::class)->logPlatform('market_rule.official_model_update', 'market_rule_set', (string) $row->id, ['diffBefore' => $before, 'diffAfter' => ['value' => $value, 'reference' => $reference]]);
                $out['updated']++;
            } else {
                $new = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->forceCreate(['market_key' => $market, 'domain' => $map['domain'], 'rule_key' => $map['rule_key'],
                    'scope' => MarketRuleSet::NATIONAL, 'value' => $value, 'effective_from' => $from, 'source' => 'official_model', 'reference' => $reference, 'review_status' => RuleReviewStatus::TO_REVIEW]);
                app(AuditLogger::class)->logPlatform('market_rule.version_published', 'market_rule_set', (string) $new->id, ['metadata' => ['origin' => 'official_model', 'value' => $value]]);
                $out['created']++;
            }
        });

        return $row ? 'updated' : 'created';
    }
}
