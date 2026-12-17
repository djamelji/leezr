<?php

namespace App\Modules\Workforce\Planning\Home;

use App\Core\Home\HomeContext;
use App\Core\Home\HomePriority;
use App\Core\Home\HomePriorityProvider;
use App\Core\Workforce\ShiftTime;
use App\Modules\Workforce\ReadModels\CoverageReadModel;
use App\Modules\Workforce\Security\WorkforceAccess;
use Carbon\CarbonImmutable;

/**
 * R2.3 (G6, Q5) — Planning contribution to the company home : « Planning de demain · une affectation à compléter ».
 *
 * REAL only : the staffing needs the company declared (coverage requirements) that tomorrow's planning does not fill,
 * read from THE coverage engine (CoverageReadModel, the planning's own « couverture » line), inside the reader's
 * planning perimeter (Q1). No need declared → nothing (a planning anomaly is never inferred from headcounts).
 */
class PlanningHomePriorities implements \App\Core\Home\HomeSource, HomePriorityProvider
{
    public function appliesTo(\App\Core\Home\HomeContext $ctx): bool
    {
        return $ctx->can('workforce.planning_view');
    }

    public function priorities(HomeContext $home): array
    {
        if (! $this->appliesTo($home)) {
            return [];
        }
        $companyId = (int) $home->company->id;
        $tomorrow = CarbonImmutable::now(ShiftTime::companyZone($companyId))->addDay()->toDateString();
        $coverage = CoverageReadModel::forRange($companyId, $tomorrow, $tomorrow, employeeIds: WorkforceAccess::scopeIdsOrNull($home->request, 'planning'));
        $short = collect($coverage['requirements'])->filter(fn (array $r) => $r['gap'] > 0)->sortBy('start_time')->values();
        if ($short->isEmpty()) {
            return [];
        }
        $first = $short->first();

        return [HomePriority::make('planning_gaps_tomorrow', (int) $short->sum('gap'), 'warning', 'tabler-calendar-exclamation',
            ['name' => 'company-workforce-planning', 'query' => ['date' => $tomorrow]], 'time',
            ['subject' => (string) ($first['label'] ?? ''), 'detail' => substr((string) $first['start_time'], 0, 5), 'due_at' => $tomorrow])];
    }
}
