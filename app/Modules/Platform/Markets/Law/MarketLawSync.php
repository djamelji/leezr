<?php

namespace App\Modules\Platform\Markets\Law;

use App\Core\Audit\AuditLogger;
use App\Core\Markets\MarketRuleSet;
use App\Core\Rules\ArticulationMode;
use App\Core\Rules\RuleReviewStatus;
use App\Modules\Workforce\Conventions\ConventionSyncRun;
use Illuminate\Support\Facades\Cache;

/**
 * ADR-925 — feeds a Market's rules from its official labour code, into the EXISTING legal review :
 *   - every value is extracted from the article text and GROUNDED (each excerpt must appear verbatim in the article) ;
 *   - a rule the Market does not carry yet → a new dated version « to review » (never validated here) ;
 *   - same value as the current version → confirmed (nothing written) ;
 *   - another value, from a NEWER version of the article → a new dated version « to review » (the former keeps applying
 *     until the legal reviewer validates the new one) ; from an older or same-dated text → held as a conflict ;
 *   - a rule held by its definition (units to normalise first) → said, never published ;
 *   - a validated version is NEVER modified. Once validated, the companies inherit it by resolution at its date (nothing
 *     copied) ; their lawful own settings are kept by the engines' articulation.
 */
final class MarketLawSync
{
    public function run(string $market, LabourCodeSource $source): ConventionSyncRun
    {
        $extractor = config('conventions.law.extractors.'.$market);
        abort_unless($extractor && class_exists($extractor), 422, 'No labour code extractor for this Market');
        $lock = Cache::lock('market-law-sync:'.$market, 900);
        if (! $lock->get()) {
            return ConventionSyncRun::create(['source' => 'law', 'market_key' => $market, 'status' => 'refused', 'error' => 'already_running', 'started_at' => now(), 'finished_at' => now()]);
        }
        $run = ConventionSyncRun::create(['source' => 'law', 'market_key' => $market, 'status' => 'running', 'started_at' => now()]);
        $rules = [];
        try {
            foreach ($extractor::definitions() as $def) {
                $rules[$def['rule_key']] = $this->one($market, $def, $source, $run);
            }
            $counts = collect($rules)->countBy('outcome')->all();
            $run->forceFill(['status' => 'succeeded', 'finished_at' => now(), 'stats' => ['source' => $source->name(), 'counts' => $counts, 'rules' => $rules]])->save();
        } catch (\Throwable $e) {
            $run->forceFill(['status' => 'failed', 'finished_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 500), 'stats' => ['rules' => $rules]])->save();
        } finally {
            $lock->release();
        }

        return $run;
    }

    private function one(string $market, array $def, LabourCodeSource $source, ConventionSyncRun $run): array
    {
        $articles = [];
        foreach ($def['articles'] as $num) {
            $a = $source->article($num);
            if (! $a) {
                return ['outcome' => 'unavailable', 'article' => $num];
            }
            $articles[$num] = $a;
        }
        $res = ($def['extract'])(array_map(fn ($a) => $a['text'], $articles));
        if (! $res) {
            return ['outcome' => 'no_match', 'articles' => array_keys($articles)]; // the text changed : said, nothing guessed
        }
        [$value, $excerpts] = $res;
        foreach ($excerpts as $num => $ex) {
            if (! str_contains($articles[$num]['text'], $ex)) {
                return ['outcome' => 'ungrounded', 'article' => $num];
            }
        }
        $versionDate = collect($articles)->pluck('version_date')->filter()->max() ?? now()->toDateString();
        $legal = ['source' => $source->name(), 'unit' => $def['unit'], 'conditions' => $def['conditions'], 'exceptions' => $def['exceptions'], 'controls' => $def['controls'],
            'articles' => collect($articles)->map(fn ($a, $num) => ['num' => $num, 'legiarti' => $a['legiarti'] ?? null, 'version_date' => $a['version_date'] ?? null,
                'url' => $a['url'] ?? null, 'legifrance_url' => $a['legifrance_url'] ?? null, 'excerpt' => $excerpts[$num] ?? null])->values()->all()];
        $current = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', $market)->domain($def['domain'])->forRule($def['rule_key'])
            ->where('scope', MarketRuleSet::NATIONAL)->orderByDesc('effective_from')->first();
        $core = fn ($v) => collect((array) $v)->except('_legal')->all();
        $out = ['value' => $value, 'articles' => array_keys($articles), 'version_date' => $versionDate];

        if ($current && $core($current->value) == $value) {
            return $out + ['outcome' => 'confirmed', 'version_id' => $current->id, 'review_status' => $current->effectiveReviewStatus()];
        }
        if (isset($def['hold'])) {
            return $out + ['outcome' => 'held', 'reason' => $def['hold'], 'current' => $current ? $core($current->value) : null];
        }
        if ($current && $current->effective_from->toDateString() >= $versionDate) {
            return $out + ['outcome' => 'conflict', 'version_id' => $current->id, 'current' => $core($current->value)];
        }
        $row = MarketRuleSet::query()->create(['market_key' => $market, 'domain' => $def['domain'], 'rule_key' => $def['rule_key'], 'value' => $value + ['_legal' => $legal],
            'scope' => MarketRuleSet::NATIONAL, 'articulation' => ArticulationMode::normalise($def['articulation'], array_keys($value)), 'review_status' => RuleReviewStatus::TO_REVIEW,
            'effective_from' => $versionDate, 'source' => 'official', 'reference' => 'Code du travail '.implode(', ', array_keys($articles)).' ('.collect($articles)->pluck('legiarti')->filter()->implode(', ').')']);
        app(AuditLogger::class)->logPlatform('market_rule.version_published', 'market_rule_set', (string) $row->id, ['diffBefore' => ['value' => $current ? $core($current->value) : null],
            'diffAfter' => ['value' => $value, 'effective_from' => $versionDate, 'reference' => $row->reference], 'metadata' => ['origin' => 'official_source', 'run' => $run->id, 'source' => $source->name()]]);

        return $out + ['outcome' => $current ? 'new_version' : 'created', 'version_id' => $row->id];
    }
}
