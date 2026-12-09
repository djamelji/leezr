<?php

namespace App\Modules\Platform\Markets\Law;

use App\Modules\Platform\Markets\Rules\RuleAutoValidator;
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
    /**
     * ADR-945 — `$simulate` : the same extraction and comparison, nothing written (outcomes `to_create` / `to_add_version`) ;
     * a real run first saves the Market's current rule versions (JSON backup, path in the run) — it only ever ADDS versions
     * « to review », so the backup is the proof of what was there before.
     */
    public function run(string $market, LabourCodeSource $source, bool $simulate = false, ?int $actorId = null, ?array $only = null): ConventionSyncRun
    {
        $extractor = config('conventions.law.extractors.'.$market);
        abort_unless($extractor && class_exists($extractor), 422, 'No labour code extractor for this Market');
        $lock = Cache::lock('market-law-sync:'.$market, 900);
        if (! $lock->get()) {
            return ConventionSyncRun::create(['source' => 'law', 'market_key' => $market, 'status' => 'refused', 'error' => 'already_running', 'started_at' => now(), 'finished_at' => now()]);
        }
        $run = ConventionSyncRun::create(['source' => 'law', 'market_key' => $market, 'status' => 'running', 'started_at' => now()]);
        $rules = [];
        $backup = null;
        try {
            if (! $simulate) {
                $backup = $this->backup($market, $run);
            }
            foreach ($extractor::definitions() as $def) {
                if ($only !== null && ! in_array($def['rule_key'], $only, true)) {
                    continue; // ADR-945 : an import limited to the rules the operator selected
                }
                $rules[$def['rule_key']] = $this->one($market, $def, $source, $run, $simulate);
            }
            if (! $simulate && RuleAutoValidator::enabled()) { // ADR-960 : the new versions that pass every proof apply by themselves
                $auto = app(RuleAutoValidator::class)->runMarket($market);
            }
            $counts = collect($rules)->countBy('outcome')->all();
            $run->forceFill(['status' => $simulate ? 'simulated' : 'succeeded', 'finished_at' => now(),
                'stats' => ['source' => $source->name(), 'counts' => $counts, 'rules' => $rules, 'simulation' => $simulate, 'backup' => $backup, 'actor' => $actorId, 'only' => $only,
                    'auto_validation' => isset($auto) ? ['validated' => count($auto['validated']), 'exceptions' => count($auto['exceptions'])] : null]])->save();
        } catch (\Throwable $e) {
            $run->forceFill(['status' => 'failed', 'finished_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 500), 'stats' => ['rules' => $rules, 'simulation' => $simulate, 'backup' => $backup, 'actor' => $actorId]])->save();
        } finally {
            $lock->release();
        }

        return $run;
    }

    /** the Market's rule versions before the import (all scopes, all statuses) — JSON on the local disk */
    private function backup(string $market, ConventionSyncRun $run): array
    {
        $rows = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', $market)->orderBy('id')->get()
            ->map(fn ($r) => $r->only(['id', 'domain', 'rule_key', 'scope', 'value', 'reviewed_value', 'review_status', 'effective_from', 'effective_until', 'source', 'reference']))->all();
        $path = 'backups/market-law/'.$market.'-run'.$run->id.'-'.now()->format('Ymd-His').'.json';
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, json_encode(['market' => $market, 'run' => $run->id, 'at' => now()->toIso8601String(), 'rows' => $rows], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return ['path' => $path, 'rows' => count($rows)];
    }

    private function one(string $market, array $def, LabourCodeSource $source, ConventionSyncRun $run, bool $simulate = false): array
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
        if ($simulate) {
            return $out + ['outcome' => $current ? 'to_add_version' : 'to_create', 'current' => $current ? $core($current->value) : null];
        }
        $row = MarketRuleSet::query()->create(['market_key' => $market, 'domain' => $def['domain'], 'rule_key' => $def['rule_key'], 'value' => $value + ['_legal' => $legal],
            'scope' => MarketRuleSet::NATIONAL, 'articulation' => ArticulationMode::normalise($def['articulation'], array_keys($value)), 'review_status' => RuleReviewStatus::TO_REVIEW,
            'effective_from' => $versionDate, 'source' => 'official', 'reference' => 'Code du travail '.implode(', ', array_keys($articles)).' ('.collect($articles)->pluck('legiarti')->filter()->implode(', ').')']);
        app(AuditLogger::class)->logPlatform('market_rule.version_published', 'market_rule_set', (string) $row->id, ['diffBefore' => ['value' => $current ? $core($current->value) : null],
            'diffAfter' => ['value' => $value, 'effective_from' => $versionDate, 'reference' => $row->reference], 'metadata' => ['origin' => 'official_source', 'run' => $run->id, 'source' => $source->name()]]);

        return $out + ['outcome' => $current ? 'new_version' : 'created', 'version_id' => $row->id];
    }
}
