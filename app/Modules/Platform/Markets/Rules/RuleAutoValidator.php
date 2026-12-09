<?php

namespace App\Modules\Platform\Markets\Rules;

use App\Core\Audit\AuditLogger;
use App\Core\Markets\MarketRuleSet;
use App\Core\Rules\RuleDefinitionRegistry;
use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-960 — AUTOMATIC application of a rule version on MACHINE-CHECKED EVIDENCE (decision of the owner, 2026-12-09 :
 * « automatic, updated when the law or a convention changes, adapting itself »). The same chain as before
 * (ConventionWatch / MarketLawSync → extraction → versions) ; what changes is who validates : a version that passes
 * EVERY proof is validated by the system (origin `automatic`, its proofs stored) and applies at its date through the
 * existing resolution ; any version that fails one proof is an EXCEPTION (the reasons stored, the former version keeps
 * applying). A human review stays possible afterwards (post-control) and always wins : a version a reviewer sent back is
 * never re-validated automatically, a human validation is never touched.
 *
 * Proofs (all required) :
 *  - official identifier : LEGI / KALI / JORF article id (never a free « source ») ;
 *  - grounded : the excerpt the value was read from appears VERBATIM in the official article (conventions) / is carried
 *    by the import with its article id (Market law, MarketLawSync grounds every excerpt) ;
 *  - real date (never the 2000-01-01 placeholder) ; known rule definition (Market) ;
 *  - zero anomaly (RuleReviewAnomalies : references disagree, below the minimum, grid structure, traceability) ;
 *  - complete structure (tiers distinguished by seniority or population ; grids with amounts) ; extraction confidence ;
 *  - plausible against the version in force : a money amount never decreases and never jumps beyond +25 %.
 * Universal : no market, trade or convention is named here.
 */
final class RuleAutoValidator
{
    public const ORIGIN_AUTOMATIC = 'automatic';
    public const ORIGIN_HUMAN = 'human';
    public const VERSION = 'adr960.v1';
    public const MIN_CONFIDENCE = 0.8;
    public const MAX_RISE = 0.25;

    private const OFFICIAL_ID = '/\b(LEGI|KALI|JORF)(ARTI|TEXT)\d{6,}/';

    public static function enabled(): bool
    {
        return (bool) config('regulatory.auto_apply', false);
    }

    /** @return array{validated: list<array>, exceptions: list<array>, skipped: int, simulated: bool} */
    public function runMarket(string $marketKey, bool $simulate = false): array
    {
        $rows = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', $marketKey)->orderBy('effective_from')->orderBy('id')->get();
        $anomalies = RuleReviewAnomalies::forMarket($marketKey);
        $out = ['validated' => [], 'exceptions' => [], 'skipped' => 0, 'simulated' => $simulate];
        foreach ($rows as $r) {
            if (! $this->candidate($r)) {
                $out['skipped']++;

                continue;
            }
            $previous = $rows->filter(fn ($p) => $p->id !== $r->id && $p->domain === $r->domain && $p->rule_key === $r->rule_key && ($p->scope ?? null) === ($r->scope ?? null)
                && $p->effective_from && $r->effective_from && $p->effective_from->lt($r->effective_from) && $p->effectiveReviewStatus() === RuleReviewStatus::VALIDATED)->last();
            $checks = $this->marketChecks($r, $anomalies[$r->id] ?? [], $previous);
            $this->record($r, $checks, $simulate, $out, $r->domain.'.'.$r->rule_key, 'market_rule');
        }

        return $out;
    }

    /** @return array{validated: list<array>, exceptions: list<array>, skipped: int, simulated: bool} */
    public function runConvention(ConventionCollective $cc, bool $simulate = false): array
    {
        $rules = ConventionCollectiveRule::query()->where('convention_collective_id', $cc->id)->orderBy('effective_from')->orderBy('id')->get();
        $anomalies = RuleReviewAnomalies::forConvention($cc->id, (string) $cc->market_key);
        $extractions = Schema::hasTable('convention_extractions')
            ? DB::table('convention_extractions')->whereIn('convention_collective_rule_id', $rules->pluck('id'))->orderBy('id')->get()->groupBy('convention_collective_rule_id')
            : collect();
        $out = ['validated' => [], 'exceptions' => [], 'skipped' => 0, 'simulated' => $simulate];
        foreach ($rules as $r) {
            if (! $this->candidate($r)) {
                $out['skipped']++;

                continue;
            }
            $previous = $rules->filter(fn ($p) => $p->id !== $r->id && $p->rule_key === $r->rule_key && (string) $p->population_key === (string) $r->population_key
                && $p->effective_from && $r->effective_from && $p->effective_from->lt($r->effective_from) && $p->effectiveReviewStatus() === RuleReviewStatus::VALIDATED)->last();
            $checks = $this->conventionChecks($r, $anomalies[$r->id] ?? [], ($extractions[$r->id] ?? collect())->last(), $previous);
            if ($this->record($r, $checks, $simulate, $out, $r->rule_key.($r->population_key ? ' ('.$r->population_key.')' : ''), 'convention_rule') && ! $simulate) {
                app(\App\Modules\Workforce\Conventions\ConventionValidationPipeline::class)->onValidated($r->fresh());
            }
        }

        return $out;
    }

    /** every convention in use or attached to a trade of the market, then the market itself */
    public function runAll(string $marketKey, bool $simulate = false): array
    {
        $out = ['market' => $this->runMarket($marketKey, $simulate), 'conventions' => []];
        foreach (ConventionCollective::query()->forMarket($marketKey)->whereHas('rules')->get() as $cc) {
            $out['conventions'][$cc->id] = $this->runConvention($cc, $simulate);
        }

        return $out;
    }

    /** never a version already validated, never one a human reviewer looked at (validated or sent back) */
    private function candidate($r): bool
    {
        if ($r->effectiveReviewStatus() === RuleReviewStatus::VALIDATED || $r->review_status === RuleReviewStatus::DRAFT) {
            return false;
        }

        return $r->legal_reviewed_by === null;
    }

    private function marketChecks(MarketRuleSet $r, array $anomalies, ?MarketRuleSet $previous): array
    {
        $value = (array) $r->value;
        $articles = (array) data_get($value, '_legal.articles', []);
        $ids = collect($articles)->pluck('legiarti')->filter()->values()->all();
        if (! $ids && preg_match_all(self::OFFICIAL_ID, (string) $r->reference, $m)) {
            $ids = $m[0];
        }
        $grounded = $articles !== [] && collect($articles)->every(fn ($a) => trim((string) ($a['excerpt'] ?? '')) !== '' && ! empty($a['legiarti']));
        if ($model = self::modelProof($value)) { // ADR-960.1 — an official machine-readable model : publisher, rule read, file hash
            $ids = [$model['publisher']];
            $grounded = true;
        }

        return [
            'official_id' => ['ok' => $ids !== [], 'detail' => implode(', ', $ids)],
            'grounded' => ['ok' => $grounded, 'detail' => $grounded ? count($articles).' article(s)' : null],
            'dated' => ['ok' => $r->effective_from && $r->effective_from->toDateString() !== RuleReviewAnomalies::PLACEHOLDER_DATE, 'detail' => $r->effective_from?->toDateString()],
            'known_definition' => ['ok' => RuleDefinitionRegistry::get((string) $r->domain, (string) $r->rule_key) !== null || $this->lawDefinition((string) $r->market_key, (string) $r->rule_key)
                || collect(config('regulatory.social_model.'.$r->market_key.'.rules', []))->contains(fn ($m) => $m['domain'] === $r->domain && $m['rule_key'] === $r->rule_key), 'detail' => null],
            'no_anomaly' => ['ok' => $anomalies === [], 'detail' => collect($anomalies)->pluck('type')->implode(', ') ?: null],
            'plausible' => $this->plausible($value, $previous ? (array) $previous->value : null),
        ];
    }

    private function conventionChecks(ConventionCollectiveRule $r, array $anomalies, ?object $extraction, ?ConventionCollectiveRule $previous): array
    {
        $article = $extraction?->convention_article_id ? DB::table('convention_articles')->where('id', $extraction->convention_article_id)->first(['content', 'source_ref']) : null;
        $norm = fn ($s) => preg_replace('/\s+/u', ' ', trim(html_entity_decode(strip_tags((string) $s), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $excerpt = $norm($extraction?->excerpt);
        $rows = (array) data_get($r->value, 'rows', []);
        if ($rows !== [] && $article) {
            // a grid : every amount it carries is read in the official article (the excerpt of a table is only its header)
            $amounts = collect($rows)->flatMap(fn ($row) => (array) ($row['amounts'] ?? []))->filter(fn ($a) => is_numeric($a))->map(fn ($a) => round((float) $a, 4));
            preg_match_all('/\d[\d\s\x{00A0}\x{202F}]*(?:[.,]\d+)?/u', (string) $article->content, $nums);
            $inText = collect($nums[0])->map(fn ($n) => (string) round((float) str_replace([' ', "\u{00A0}", "\u{202F}", ','], ['', '', '', '.'], $n), 4))->flip();
            $missing = $amounts->reject(fn ($a) => $inText->has((string) $a))->values();
            $grounded = $amounts->isNotEmpty() && $missing->isEmpty();
        } else {
            $grounded = $excerpt !== '' && $article && str_contains($norm($article->content), $excerpt);
        }
        preg_match_all(self::OFFICIAL_ID, (string) $r->reference.' '.($article->source_ref ?? ''), $m);
        $proposal = is_string($extraction?->proposal) ? json_decode($extraction->proposal, true) : (array) ($extraction?->proposal ?? []);
        $confidence = $extraction ? (float) $extraction->confidence : 0.0;

        return [
            'official_id' => ['ok' => $m[0] !== [], 'detail' => implode(', ', array_unique($m[0]))],
            'grounded' => ['ok' => $grounded, 'detail' => $grounded ? 'excerpt verbatim in the official article' : null],
            'dated' => ['ok' => $r->effective_from && $r->effective_from->toDateString() !== RuleReviewAnomalies::PLACEHOLDER_DATE, 'detail' => $r->effective_from?->toDateString()],
            'confidence' => ['ok' => $confidence >= self::MIN_CONFIDENCE && empty($proposal['note']), 'detail' => number_format($confidence, 2).(! empty($proposal['note']) ? ' — '.$proposal['note'] : '')],
            'no_anomaly' => ['ok' => $anomalies === [], 'detail' => collect($anomalies)->pluck('type')->implode(', ') ?: null],
            'structure' => $this->structure((array) $r->value),
            'plausible' => $this->plausible((array) $r->value, $previous ? (array) $previous->value : null),
        ];
    }

    /**
     * ADR-960.1 — the proof of a value read from an official machine-readable model (SocialModelSync) : publisher, url, rule,
     * file hash, and the amount equal to what was read. Null when the value carries no such proof.
     */
    public static function modelProof(mixed $value): ?array
    {
        $src = (array) data_get($value, '_source', []);
        if (empty($src['publisher']) || empty($src['url']) || empty($src['rule']) || empty($src['sha256']) || ! is_numeric($src['read'] ?? null)) {
            return null;
        }

        return (int) round(((float) $src['read']) * 100) === (int) data_get($value, 'amount') ? $src : null;
    }

    /** a rule the Market's labour-code extractor defines (it grounded the value itself) */
    private function lawDefinition(string $market, string $ruleKey): bool
    {
        $extractor = config('conventions.law.extractors.'.$market);

        return $extractor && method_exists($extractor, 'definitions') && collect($extractor::definitions())->contains(fn ($d) => ($d['rule_key'] ?? null) === $ruleKey);
    }

    /** tiers must be told apart (seniority bounds or population) ; a grid must carry amounts */
    private function structure(array $value): array
    {
        foreach ($value as $key => $list) {
            if (! is_array($list) || ! array_is_list($list) || count($list) < 2 || ! is_array($list[0] ?? null) || ! array_key_exists('duration', $list[0])) {
                continue;
            }
            $signatures = collect($list)->map(fn ($t) => json_encode([$t['seniority_from_months'] ?? null, $t['seniority_to_months'] ?? null, $t['population'] ?? null, $t['category'] ?? null]));
            if ($signatures->unique()->count() < count($list)) {
                return ['ok' => false, 'detail' => "tiers of « {$key} » not told apart (seniority / population)"];
            }
        }
        if (isset($value['rows'])) {
            $rows = collect((array) $value['rows']);
            $empty = $rows->filter(fn ($row) => collect($row['amounts'] ?? [])->filter(fn ($a) => is_numeric($a) && (float) $a > 0)->isEmpty());
            if ($rows->isEmpty() || $empty->isNotEmpty()) {
                return ['ok' => false, 'detail' => $rows->isEmpty() ? 'empty grid' : $empty->count().' row(s) without amount'];
            }
        }

        return ['ok' => true, 'detail' => null];
    }

    /** money amounts never decrease and never rise beyond MAX_RISE against the version in force before */
    private function plausible(array $value, ?array $previous): array
    {
        if ($previous === null) {
            return ['ok' => true, 'detail' => 'first version'];
        }
        $now = $this->money($value);
        $before = $this->money($previous);
        foreach ($now as $path => $amount) {
            if (! isset($before[$path]) || $before[$path] <= 0) {
                continue;
            }
            $ratio = $amount / $before[$path];
            if ($ratio < 1 || $ratio > 1 + self::MAX_RISE) {
                return ['ok' => false, 'detail' => "{$path} : {$before[$path]} → {$amount}"];
            }
        }

        return ['ok' => true, 'detail' => null];
    }

    /** @return array<string, float> money leaves : `amount` with a currency, `*_cents`, grid `amounts` */
    private function money(array $v, string $prefix = ''): array
    {
        $out = [];
        if (isset($v['amount'], $v['currency']) && is_numeric($v['amount'])) {
            $out[$prefix.'amount'] = (float) $v['amount'];
        }
        foreach ((array) ($v['rows'] ?? []) as $i => $row) {
            foreach ((array) ($row['amounts'] ?? []) as $j => $a) {
                if (is_numeric($a)) {
                    $out[$prefix.'rows.'.($row['key'] ?? $row['coefficient'] ?? $i).'.'.$j] = (float) $a;
                }
            }
        }
        foreach ($v as $k => $x) {
            if (is_string($k) && str_ends_with($k, '_cents') && is_numeric($x)) {
                $out[$prefix.$k] = (float) $x;
            }
        }

        return $out;
    }

    /** @return bool validated */
    private function record($row, array $checks, bool $simulate, array &$out, string $label, string $kind): bool
    {
        $failed = collect($checks)->filter(fn ($c) => ! $c['ok']);
        $evidence = ['validator' => self::VERSION, 'at' => now()->toIso8601String(), 'outcome' => $failed->isEmpty() ? 'validated' : 'exception',
            'checks' => $checks, 'failed' => $failed->keys()->values()->all()];
        $line = ['id' => $row->id, 'rule' => $label, 'from' => $row->effective_from?->toDateString(), 'failed' => $evidence['failed'],
            'details' => $failed->map(fn ($c) => $c['detail'])->filter()->all()];
        if ($failed->isEmpty()) {
            $out['validated'][] = $line;
        } else {
            $out['exceptions'][] = $line;
        }
        if ($simulate) {
            return false;
        }
        if ($failed->isEmpty()) {
            $row->forceFill(['review_status' => RuleReviewStatus::VALIDATED, 'reviewed_value' => $row->value, 'review_origin' => self::ORIGIN_AUTOMATIC,
                'legal_reviewed_by' => null, 'legal_reviewed_at' => now(), 'legal_review_note' => __('market_rules.auto_validated_note'), 'review_evidence' => $evidence])->save();
            app(AuditLogger::class)->logPlatform($kind.'.auto_validated', $kind === 'market_rule' ? 'market_rule_set' : 'convention_collective_rule', (string) $row->id,
                ['metadata' => ['rule' => $label, 'value' => $row->value, 'evidence' => $evidence]]);

            return true;
        }
        $row->forceFill(['review_evidence' => $evidence])->save(); // the exception and its reasons, said on the Platform screens

        return false;
    }
}
