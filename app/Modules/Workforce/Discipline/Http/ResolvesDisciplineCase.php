<?php

namespace App\Modules\Workforce\Discipline\Http;

use App\Core\Audit\AuditLogger;
use App\Modules\Workforce\Discipline\DisciplineCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-962.81/82 — resolving a case of the company, under the reader / conductor perimeters ; domain refusals as 409. */
trait ResolvesDisciplineCase
{
    private function after(DisciplineCase $c, string $action): JsonResponse
    {
        app(AuditLogger::class)->logCompany((int) $c->company_id, $action, 'discipline_case', (string) $c->id, []);

        return response()->json(['case' => DisciplineCasePresenter::present($c->fresh(), true)]);
    }

    private function case(Request $request, int $id): DisciplineCase
    {
        $c = DisciplineCase::query()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
        $e = (int) $c->employee_id;
        abort_unless(DisciplineAccess::canOpen($request, $e) || DisciplineAccess::canViewFacts($request, $e) || DisciplineAccess::canDecide($request, $e) || DisciplineAccess::canNotify($request, $e), 404);

        return $c;
    }

    private function conducted(Request $request, int $id): DisciplineCase
    {
        $c = $this->case($request, $id);
        abort_unless(DisciplineAccess::canOpen($request, (int) $c->employee_id), 403);

        return $c;
    }

    private function domain(callable $fn)
    {
        try {
            return $fn();
        } catch (\DomainException $e) {
            abort(response()->json(['message' => $e->getMessage()], 409));
        }
    }
}
