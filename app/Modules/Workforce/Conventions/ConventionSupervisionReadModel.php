<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Models\Company;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;
use Illuminate\Support\Facades\DB;

/** ADR-918 (O7) — read model of the Platform supervision of the shared legal referential (aggregates only). */
final class ConventionSupervisionReadModel
{
    public static function overview(): array
    {
        $coverage = ConventionCollectiveRule::query()->get(['id', 'convention_collective_id', 'rule_type', 'review_status', 'value', 'reviewed_value'])
            ->groupBy('convention_collective_id')
            ->map(fn ($rules) => $rules->groupBy('rule_type')->map(fn ($g) => ['validated' => $g->filter(fn ($r) => $r->isApplicable())->count(), 'total' => $g->count()]));
        $articles = ConventionArticle::query()->select('convention_collective_id', DB::raw('count(*) n'), DB::raw('sum(case when extracted_at is null then 0 else 1 end) read_n'))
            ->groupBy('convention_collective_id')->get()->keyBy('convention_collective_id');
        $openChanges = ConventionChange::query()->where('status', 'open')->select('convention_collective_id', DB::raw('count(*) n'))->groupBy('convention_collective_id')->pluck('n', 'convention_collective_id');
        $waiting = ConventionChangeImpact::query()->where('convention_change_impacts.treatment', 'company_confirmation')->where('convention_change_impacts.status', 'proposed')
            ->join('convention_changes', 'convention_changes.id', '=', 'convention_change_impacts.convention_change_id')
            ->select('convention_changes.convention_collective_id', DB::raw('count(*) n'))->groupBy('convention_changes.convention_collective_id')->pluck('n', 'convention_collective_id');

        return [
            'conventions' => ConventionCollective::query()->orderBy('market_key')->orderBy('short_name')->get()->map(fn ($c) => [
                'id' => $c->id, 'idcc' => $c->idcc, 'name' => $c->short_name, 'market_key' => $c->market_key, 'active' => (bool) $c->is_active, 'source_url' => $c->legal_source_url,
                'evidence' => $c->activity_criteria ? ['basis' => $c->activity_criteria['basis'] ?? 'published_scope', 'codes' => $c->activity_criteria['codes'] ?? [], 'as_of' => $c->activity_criteria['as_of'] ?? null] : null,
                'coverage' => $coverage[$c->id] ?? (object) [],
                'articles' => (int) ($articles[$c->id]->n ?? 0), 'articles_read' => (int) ($articles[$c->id]->read_n ?? 0),
                'companies' => Company::query()->where('default_convention_collective_id', $c->id)->count(),
                'open_changes' => (int) ($openChanges[$c->id] ?? 0), 'waiting_company_decisions' => (int) ($waiting[$c->id] ?? 0)])->values(),
            'runs' => ConventionSyncRun::query()->latest('id')->limit(20)->get(['id', 'source', 'market_key', 'status', 'error', 'started_at', 'finished_at']),
            'texts_available' => (new KaliArchiveReader((string) config('conventions.kali_archive')))->available(),
        ];
    }
}
