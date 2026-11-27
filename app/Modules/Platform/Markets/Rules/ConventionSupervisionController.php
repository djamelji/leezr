<?php

namespace App\Modules\Platform\Markets\Rules;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\ConventionCollectiveRule;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Conventions\ConventionArticle;
use App\Modules\Workforce\Conventions\ConventionChange;
use App\Modules\Workforce\Conventions\ConventionChangeImpact;
use App\Modules\Workforce\Conventions\ConventionSyncRun;
use App\Modules\Workforce\Conventions\ConventionTextSync;
use App\Modules\Workforce\Conventions\Extraction\ProvisionExtractionService;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * ADR-918 (O7) — supervision of the SHARED legal referential : for each convention, where its correspondence comes from,
 * how much of it is legally validated (by family), its official texts and extractions, the companies using it, the
 * open changes and the decisions waiting in companies ; the recent runs. Importing a convention's texts is an operator
 * action, synchronous and isolated (never a scheduler) ; validation stays the existing legal review.
 */
class ConventionSupervisionController extends Controller
{
    public function index(): JsonResponse
    {
        $coverage = ConventionCollectiveRule::query()->get(['id', 'convention_collective_id', 'rule_type', 'review_status', 'value', 'reviewed_value'])
            ->groupBy('convention_collective_id')
            ->map(fn ($rules) => $rules->groupBy('rule_type')->map(fn ($g) => ['validated' => $g->filter(fn ($r) => $r->isApplicable())->count(), 'total' => $g->count()]));
        $articles = ConventionArticle::query()->select('convention_collective_id', DB::raw('count(*) n'), DB::raw('sum(case when extracted_at is null then 0 else 1 end) read_n'))
            ->groupBy('convention_collective_id')->get()->keyBy('convention_collective_id');
        $openChanges = ConventionChange::query()->where('status', 'open')->select('convention_collective_id', DB::raw('count(*) n'))->groupBy('convention_collective_id')->pluck('n', 'convention_collective_id');
        $waiting = ConventionChangeImpact::query()->where('convention_change_impacts.treatment', 'company_confirmation')->where('convention_change_impacts.status', 'proposed')->join('convention_changes', 'convention_changes.id', '=', 'convention_change_impacts.convention_change_id')
            ->select('convention_changes.convention_collective_id', DB::raw('count(*) n'))->groupBy('convention_changes.convention_collective_id')->pluck('n', 'convention_collective_id');

        return response()->json([
            'conventions' => ConventionCollective::query()->orderBy('market_key')->orderBy('short_name')->get()->map(fn ($c) => [
                'id' => $c->id, 'idcc' => $c->idcc, 'name' => $c->short_name, 'market_key' => $c->market_key, 'active' => (bool) $c->is_active, 'source_url' => $c->legal_source_url,
                'evidence' => $c->activity_criteria ? ['basis' => $c->activity_criteria['basis'] ?? 'published_scope', 'codes' => $c->activity_criteria['codes'] ?? [], 'as_of' => $c->activity_criteria['as_of'] ?? null] : null,
                'coverage' => $coverage[$c->id] ?? (object) [],
                'articles' => (int) ($articles[$c->id]->n ?? 0), 'articles_read' => (int) ($articles[$c->id]->read_n ?? 0),
                'companies' => \App\Core\Models\Company::query()->where('default_convention_collective_id', $c->id)->count(),
                'open_changes' => (int) ($openChanges[$c->id] ?? 0), 'waiting_company_decisions' => (int) ($waiting[$c->id] ?? 0)])->values(),
            'runs' => ConventionSyncRun::query()->latest('id')->limit(20)->get(['id', 'source', 'market_key', 'status', 'error', 'started_at', 'finished_at']),
            'texts_available' => (new KaliArchiveReader((string) config('conventions.kali_archive')))->available(),
        ]);
    }

    public function importTexts(int $id, ConventionTextSync $sync, ProvisionExtractionService $extraction): JsonResponse
    {
        $cc = ConventionCollective::findOrFail($id);
        $reader = new KaliArchiveReader((string) config('conventions.kali_archive'));
        abort_unless($reader->available(), 409, __('conventions.platform.texts_unavailable'));
        @set_time_limit(600);
        $import = $sync->run($cc, $reader, now()->toDateString());
        $out = ['import' => $import, 'extraction' => ($import['status'] ?? null) === 'succeeded' ? $extraction->extract($cc) : null];
        app(AuditLogger::class)->logPlatform('convention.texts_imported', 'convention_collective', (string) $cc->id, ['metadata' => ['import' => $import, 'extraction' => $out['extraction']]]);

        return response()->json($out);
    }
}
