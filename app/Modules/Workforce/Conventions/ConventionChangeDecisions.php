<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Decisions\DecisionProvider;
use App\Core\Home\HomeContext;

/** ADR-916 — a convention change that needs the company's agreement is a decision of whoever manages the HR settings. */
class ConventionChangeDecisions implements \App\Core\Home\HomeSource, DecisionProvider
{
    public function appliesTo(\App\Core\Home\HomeContext $ctx): bool
    {
        return $ctx->can('workforce.manage');
    }

    public function decisions(HomeContext $ctx): array
    {
        if (! $this->appliesTo($ctx)) {
            return [];
        }

        // ADR-921 : an own setting that became incompatible with the convention comes FIRST (priority) ; inherited values
        // never appear here — they follow the convention by themselves
        return ConventionChangeImpact::query()->where('company_id', $ctx->company->id)->whereIn('treatment', ['incompatible', 'company_confirmation'])->where('status', 'proposed')
            ->orderByRaw("CASE WHEN treatment = 'incompatible' THEN 0 ELSE 1 END")->orderBy('effective_from')->orderBy('id')->limit(50)->get()
            ->map(fn ($i) => ['type' => $i->treatment === 'incompatible' ? 'convention_incompatible' : 'convention_change', 'id' => (int) $i->id, 'employee' => null,
                'summary' => ['effective_from' => $i->effective_from?->toDateString()], 'priority' => $i->treatment === 'incompatible',
                'since' => $i->created_at?->toIso8601String(), 'link' => '/company/workforce/settings/convention'])
            ->values()->all();
    }
}
