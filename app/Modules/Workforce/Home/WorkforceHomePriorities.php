<?php

namespace App\Modules\Workforce\Home;

use App\Core\Home\HomeContext;
use App\Core\Home\HomePriorityProvider;
use App\Modules\Workforce\ReadModels\HomePrioritiesReadModel;

/**
 * ADR-776 — Workforce contribution to the company home. Single source of truth : the existing
 * authorised, manager-scoped, salary-free read model (ADR-682) — same gate as its own endpoint
 * (`workforce.view`), nothing recomputed here.
 */
class WorkforceHomePriorities implements \App\Core\Home\HomeSource, HomePriorityProvider
{
    private const SPACE = [
        'leave_to_approve' => 'time', 'timesheets_to_approve' => 'time', 'time_anomalies' => 'time',
        'signatures_pending' => 'documents', 'payroll_to_control' => 'payroll',
    ];

    private const DECISIONS = ['leave_to_approve', 'timesheets_to_approve', 'time_anomalies'];

    public function appliesTo(\App\Core\Home\HomeContext $ctx): bool
    {
        return $ctx->can('workforce.view');
    }

    public function priorities(HomeContext $home): array
    {
        if (! $this->appliesTo($home)) {
            return [];
        }

        // ADR-912 (U1) — what is a DECISION (leave, timesheets, punches and incidents) is listed once, in « À décider »
        // (WorkforceDecisions) : the home keeps the dated watch items only, so no figure is counted twice.
        return array_values(array_map(
            fn (array $p) => $p + ['space' => self::SPACE[$p['key']] ?? 'team'],
            array_filter(HomePrioritiesReadModel::forRequest($home->request)['priorities'] ?? [], fn (array $p) => ! in_array($p['key'], self::DECISIONS, true)),
        ));
    }
}
