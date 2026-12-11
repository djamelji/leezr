<?php

namespace App\Modules\Platform\Markets\Rules;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\ConventionCollective;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\Conventions\ConventionTextSync;
use App\Modules\Workforce\Conventions\Extraction\ProvisionExtractionService;
use App\Modules\Workforce\Conventions\Sources\KaliArchiveReader;
use Illuminate\Http\JsonResponse;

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
        return response()->json(\App\Modules\Workforce\Conventions\ConventionSupervisionReadModel::overview());
    }

    public function importTexts(int $id, ConventionTextSync $sync, ProvisionExtractionService $extraction): JsonResponse
    {
        $cc = ConventionCollective::findOrFail($id);
        $reader = new KaliArchiveReader((string) config('conventions.kali_archive'));
        abort_unless($reader->available(), 409, __('conventions.platform.texts_unavailable'));
        if (! app()->runningInConsole()) { // a web request limit : in the console (workers, tests) it would arm a deadline for the WHOLE process
            @set_time_limit(600);
        }
        $import = $sync->run($cc, $reader, now()->toDateString());
        $out = ['import' => $import, 'extraction' => ($import['status'] ?? null) === 'succeeded' ? $extraction->extract($cc) : null];
        app(AuditLogger::class)->logPlatform('convention.texts_imported', 'convention_collective', (string) $cc->id, ['metadata' => ['import' => $import, 'extraction' => $out['extraction']]]);

        return response()->json($out);
    }
}
