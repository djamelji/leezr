<?php

namespace App\Modules\Workforce\Conventions\Extraction;

use App\Core\Rules\RuleReviewStatus;
use App\Core\Workforce\ConventionCategory;
use App\Core\Workforce\ConventionCollective;
use App\Modules\Workforce\Conventions\ConventionArticle;
use App\Modules\Workforce\Conventions\ConventionExtraction;
use App\Modules\Workforce\Conventions\ProvisionSubmission;
use Illuminate\Support\Facades\DB;

/**
 * ADR-916 — automatic extraction of the provisions of every not-yet-read official article, and their SUBMISSION to the
 * existing legal review (status « to review », never validated here). Every proposal must be grounded (its excerpts
 * appear verbatim in the article) ; its category and sub-sector come from the article's place in the convention.
 */
final class ProvisionExtractionService
{
    /** @param  ?callable(string, list<string>): list<array>  $assistant  an extra extractor (the AI one by default) — same grounding and submission rules */
    public function extract(ConventionCollective $cc, ?int $limit = null, ?callable $assistant = null): array
    {
        $stats = ['articles' => 0, 'proposals' => 0, 'submitted' => 0, 'unchanged' => 0, 'held_for_review' => 0, 'rejected_ungrounded' => 0, 'rejected_invalid' => 0, 'categories' => 0];
        // by id (never by page) : marking an article read must not shift the next page
        $ids = ConventionArticle::where('convention_collective_id', $cc->id)->whereNull('extracted_at')->orderBy('id')->when($limit, fn ($q) => $q->limit($limit))->pluck('id');
        ConventionArticle::whereIn('id', $ids)->orderBy('id')->lazyById(200)
            ->each(function (ConventionArticle $a) use ($cc, &$stats, $assistant) {
                DB::transaction(function () use ($cc, $a, &$stats, $assistant) { $this->article($cc, $a, $stats, $assistant); }); // by reference : counts survive
                $stats['articles']++;
            });

        return $stats;
    }

    private function article(ConventionCollective $cc, ConventionArticle $a, array &$stats, ?callable $assistant): void
    {
        $input = ['content' => $a->content, 'topics' => (array) $a->topics];
        $proposals = ProvisionExtractors::all($input);
        if ($assistant !== null) {
            array_push($proposals, ...$assistant($a->content, $input['topics']));
        } elseif ($proposals === [] && $input['topics'] !== []) {
            $proposals = AiProvisionExtractor::propose($a->content, $input['topics']);
        }
        $seen = [];
        foreach ($proposals as $p) {
            $stats['proposals']++;
            $grounded = $p['excerpts'] !== [] && collect($p['excerpts'])->every(fn ($e) => is_string($e) && $e !== '' && str_contains($a->content, $e));
            $category = ArticleContext::category($a, $p['population_hint'] ?? null);
            $scope = in_array($p['rule_type'], ['salary_minimum', 'classification'], true) ? ArticleContext::scope($a) : null;
            $key = $scope ? preg_replace('/^(salary_minimum|classification)/', '$1.'.$scope['slug'], $p['rule_key']) : $p['rule_key'];
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $key = $seen[$key] > 1 ? $key.'.'.$seen[$key] : $key; // two tables of one article keep apart
            $res = ['outcome' => 'rejected_ungrounded', 'rule' => null];
            if ($grounded) {
                if ($category) {
                    $stats['categories'] += (int) ConventionCategory::firstOrCreate(['market_key' => $cc->market_key, 'convention_collective_id' => $cc->id, 'key' => $category],
                        ['label' => ArticleContext::CATEGORIES[$category], 'source' => 'KALI '.mb_substr((string) $a->text_title, 0, 180), 'reference' => $a->source_ref])->wasRecentlyCreated;
                }
                $res = ProvisionSubmission::submit($cc, ['domain' => $p['domain'], 'rule_type' => $p['rule_type'], 'rule_key' => $key, 'value' => $p['value'],
                    'population' => $category ? ['categories' => [$category]] : null, 'annex' => $scope['label'] ?? null,
                    'effective_from' => $a->effective_from?->toDateString() ?? now()->toDateString(), 'effective_until' => $a->effective_until?->toDateString(),
                    'reference' => trim('KALI '.$a->source_ref.($a->num ? ' — art. '.$a->num : '').' — '.$a->text_title)],
                    'extraction:'.$p['extractor'], $a->sync_run_id, RuleReviewStatus::TO_REVIEW);
            }
            $stats[$res['outcome']] = ($stats[$res['outcome']] ?? 0) + 1;
            ConventionExtraction::create(['convention_collective_id' => $cc->id, 'convention_article_id' => $a->id, 'convention_collective_rule_id' => $res['rule']?->id,
                'extractor' => $p['extractor'], 'rule_key' => mb_substr($key, 0, 100), 'excerpt' => mb_substr(implode("\n", array_map('strval', $p['excerpts'])), 0, 20000),
                'confidence' => $p['confidence'], 'outcome' => $res['outcome'], 'proposal' => array_intersect_key($p, array_flip(['value', 'note', 'population_hint']))]);
        }
        $a->update(['extracted_at' => now()]);
    }
}
