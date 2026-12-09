<?php

namespace App\Modules\Platform\Markets\Rules;

use App\Core\Audit\AuditLogger;
use App\Core\Markets\MarketRuleSet;
use App\Core\Models\Company;
use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Platform\Models\PlatformUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * C1 (ADR-907, D39) — LEGAL REVIEW of a published Market rule version or of a convention rule.
 *  - only a DESIGNATED reviewer : `review_market_rules_legal` held through a role (the super-admin bypass never counts) ;
 *  - never the operator who proposed nor the one who published the version (a third pair of eyes) ;
 *  - bound to the value reviewed (a later change of value makes it « to review » again), mandatory note, audited ;
 *  - `changes_requested` keeps the rule « to review » with the note : nothing is deleted or rewritten.
 */
final class RuleLegalReviewService
{
    public const PERMISSION = 'review_market_rules_legal';

    public static function designatedCount(): int
    {
        return PlatformUser::query()->whereHas('roles.permissions', fn ($q) => $q->where('key', self::PERMISSION))->count();
    }

    /**
     * ADR-946 — the operator who imported each version from an official source (audit of the import ; null when run from the CLI).
     *
     * @return array<int, int>
     */
    public static function importers(array $versionIds): array
    {
        return \App\Core\Audit\PlatformAuditLog::query()->where('action', 'market_rule.version_published')->where('target_type', 'market_rule_set')
            ->whereIn('target_id', array_map('strval', $versionIds))->whereNotNull('actor_id')->get(['target_id', 'actor_id', 'metadata'])
            ->filter(fn ($l) => ($l->metadata['origin'] ?? null) === 'official_source')
            ->mapWithKeys(fn ($l) => [(int) $l->target_id => (int) $l->actor_id])->all();
    }

    public static function canReview(?PlatformUser $user): bool
    {
        return (bool) $user?->holdsExplicitly(self::PERMISSION);
    }

    public function reviewMarketRule(PlatformUser $user, string $marketKey, int $versionId, array $data): string
    {
        return DB::transaction(function () use ($user, $marketKey, $versionId, $data) {
            $row = MarketRuleSet::query()->withoutGlobalScope(MarketRuleSet::SCOPE_GUARD)->where('market_key', $marketKey)->whereKey($versionId)->lockForUpdate()->firstOrFail();
            $origin = Schema::hasTable('market_rule_proposals') ? MarketRuleProposal::query()->where('market_rule_set_id', $row->id)->first() : null;
            // ADR-946 : a version imported from the official source has no proposal — the operator who ran the import is its author
            $this->assertReviewer($user, array_filter([$origin?->proposed_by, $origin?->decided_by, self::importers([$row->id])[$row->id] ?? null]));
            $before = $row->effectiveReviewStatus();
            $this->apply($row, $user, $data);
            app(AuditLogger::class)->logPlatform('market_rule.legal_review', 'market_rule_set', (string) $row->id, ['diffBefore' => ['review_status' => $before],
                'diffAfter' => ['review_status' => $row->effectiveReviewStatus(), 'note' => $data['note']], 'metadata' => ['decision' => $data['decision'], 'value' => $row->value, 'scope' => $row->scope,
                'source_checked' => (bool) ($data['source_checked'] ?? false)]]);

            return $row->effectiveReviewStatus();
        });
    }

    public function reviewConventionRule(PlatformUser $user, int $conventionId, int $ruleId, array $data): string
    {
        $status = DB::transaction(function () use ($user, $conventionId, $ruleId, $data) {
            $row = ConventionCollectiveRule::query()->where('convention_collective_id', $conventionId)->whereKey($ruleId)->lockForUpdate()->firstOrFail();
            $this->assertReviewer($user, []);
            $before = $row->effectiveReviewStatus();
            $this->apply($row, $user, $data);
            app(AuditLogger::class)->logPlatform('convention_rule.legal_review', 'convention_collective_rule', (string) $row->id, ['diffBefore' => ['review_status' => $before],
                'diffAfter' => ['review_status' => $row->effectiveReviewStatus(), 'note' => $data['note']], 'metadata' => ['decision' => $data['decision'], 'value' => $row->value,
                    'source_checked' => (bool) ($data['source_checked'] ?? false)]]);

            return $row->effectiveReviewStatus();
        });
        if ($status === RuleReviewStatus::VALIDATED) {
            // ADR-916 : impacts prepared and presets refreshed automatically after the human validation
            app(\App\Modules\Workforce\Conventions\ConventionValidationPipeline::class)->onValidated(ConventionCollectiveRule::findOrFail($ruleId));
        }

        return $status;
    }

    public function conventions(?PlatformUser $viewer): array
    {
        $cc = ConventionCollective::query()->orderBy('market_key')->orderBy('short_name')->get();
        $rules = ConventionCollectiveRule::query()->whereIn('convention_collective_id', $cc->pluck('id'))->orderBy('domain')->orderBy('rule_key')->get()->groupBy('convention_collective_id');
        // ADR-916 : an extracted provision is reviewed with the exact excerpt it was read from
        $extractions = \Illuminate\Support\Facades\Schema::hasTable('convention_extractions') ? \App\Modules\Workforce\Conventions\ConventionExtraction::query()
            ->whereIn('convention_collective_rule_id', $rules->flatten()->pluck('id'))->latest('id')->get()->unique('convention_collective_rule_id')
            ->mapWithKeys(fn ($e) => [$e->convention_collective_rule_id => ['excerpt' => $e->excerpt, 'extractor' => $e->extractor, 'confidence' => $e->confidence,
                'note' => $e->proposal['note'] ?? null, 'article_id' => $e->convention_article_id]]) : collect();
        // ADR-933 — the official article each provision was read from (number, text, dates, Légifrance address) and the
        // trail of the legal decisions taken on it (who, when, decision, note), for a reviewer who verifies at the source
        $articles = \App\Modules\Workforce\Conventions\ConventionArticle::query()->whereIn('id', $extractions->pluck('article_id')->filter()->unique())
            ->get(['id', 'source_ref', 'text_title', 'num', 'state', 'effective_from', 'effective_until'])->keyBy('id');
        $trail = \App\Core\Audit\PlatformAuditLog::query()->where('action', 'convention_rule.legal_review')->where('target_type', 'convention_collective_rule')
            ->whereIn('target_id', $rules->flatten()->pluck('id')->map(fn ($id) => (string) $id))->orderBy('id')->get(['target_id', 'actor_id', 'diff_after', 'metadata', 'created_at'])->groupBy('target_id');
        $actors = PlatformUser::query()->whereIn('id', $trail->flatten()->pluck('actor_id')->filter()->unique())->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $extractions = $extractions->map(function ($e) use ($articles) {
            $a = $e['article_id'] ? ($articles[$e['article_id']] ?? null) : null;

            return $e + ['article' => $a ? ['num' => $a->num, 'text' => $a->text_title, 'state' => $a->state, 'from' => $a->effective_from?->toDateString(), 'until' => $a->effective_until?->toDateString(),
                'url' => str_starts_with((string) $a->source_ref, 'KALIARTI') ? "https://www.legifrance.gouv.fr/conv_coll/id/{$a->source_ref}" : null, 'ref' => $a->source_ref] : null];
        });
        $names = PlatformUser::query()->whereIn('id', $rules->flatten()->pluck('legal_reviewed_by')->filter()->unique())->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);

        $anomalies = $cc->mapWithKeys(fn ($c) => [$c->id => RuleReviewAnomalies::forConvention($c->id, (string) $c->market_key)]); // ADR-958

        return ['conventions' => $cc->map(fn ($c) => ['id' => $c->id, 'idcc' => $c->idcc, 'name' => $c->short_name, 'market_key' => $c->market_key,
            'companies' => Company::query()->where('default_convention_collective_id', $c->id)->count(),
            'categories' => \App\Core\Workforce\ConventionCategory::query()->where('convention_collective_id', $c->id)->orderBy('label')->get(['id', 'key', 'label', 'source', 'archived_at']),
            'rules' => ($rules[$c->id] ?? collect())->map(fn ($r) => ['id' => $r->id, 'domain' => $r->domain, 'rule_key' => $r->rule_key, 'value' => $r->value,
                'population' => $r->population, 'population_key' => (string) $r->population_key, 'annex' => $r->annex, // C2.1
                'reference' => $r->reference, 'effective_from' => $r->effective_from?->toDateString(), 'review_status' => $r->effectiveReviewStatus(),
                'applied' => $r->isApplicable(), 'legal_reviewed_by_name' => $r->legal_reviewed_by ? ($names[$r->legal_reviewed_by] ?? null) : null,
                'legal_reviewed_at' => $r->legal_reviewed_at?->toIso8601String(), 'legal_review_note' => $r->legal_review_note,
                'review_origin' => $r->review_origin, 'review_evidence' => $r->review_evidence, // ADR-960
                'anomalies' => $anomalies[$c->id][$r->id] ?? [],
                'consumers' => $consumers = RuleConsumerRegistry::consumersOf((string) $r->domain, (string) $r->rule_key, true), 'priority' => RuleConsumerRegistry::tier($consumers),
                'extraction' => $extractions[$r->id] ?? null, 'effective_until' => $r->effective_until?->toDateString(),
                'history' => ($trail[(string) $r->id] ?? collect())->map(fn ($l) => ['by' => $actors[$l->actor_id] ?? null, 'at' => $l->created_at?->toIso8601String(),
                    'decision' => $l->metadata['decision'] ?? null, 'note' => $l->diff_after['note'] ?? null, 'source_checked' => (bool) ($l->metadata['source_checked'] ?? false)])->values()])->values()])->values(),
            'market_categories' => \App\Core\Workforce\ConventionCategory::query()->whereNull('convention_collective_id')->orderBy('market_key')->orderBy('label')->get(['id', 'market_key', 'key', 'label', 'source', 'archived_at']),
            'legal_reviewers' => self::designatedCount(), 'can_legal_review' => self::canReview($viewer)];
    }

    private function assertReviewer(PlatformUser $user, array $excluded): void
    {
        abort_unless(self::canReview($user), 403, __('market_rules.legal_reviewer_required'));
        abort_if(in_array((int) $user->id, array_map('intval', $excluded), true), 403, __('market_rules.legal_review_not_author'));
    }

    private function apply($row, PlatformUser $user, array $data): void
    {
        $validated = $data['decision'] === 'validated';
        $row->forceFill(['review_status' => $validated ? RuleReviewStatus::VALIDATED : RuleReviewStatus::TO_REVIEW, 'reviewed_value' => $validated ? $row->value : null,
            'legal_reviewed_by' => $user->id, 'legal_reviewed_at' => now(), 'legal_review_note' => $data['note']]
            + (Schema::hasColumn($row->getTable(), 'review_origin') ? ['review_origin' => RuleAutoValidator::ORIGIN_HUMAN] : []))->save(); // ADR-960 : a human review always wins
    }
}
