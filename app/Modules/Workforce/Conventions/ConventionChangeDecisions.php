<?php

namespace App\Modules\Workforce\Conventions;

use App\Core\Decisions\DecisionProvider;
use App\Core\Home\HomeContext;

/** ADR-916 — a convention change that needs the company's agreement is a decision of whoever manages the HR settings. */
class ConventionChangeDecisions implements DecisionProvider
{
    public function decisions(HomeContext $ctx): array
    {
        if (! $ctx->can('workforce.manage')) {
            return [];
        }

        return ConventionChangeImpact::query()->where('company_id', $ctx->company->id)->where('treatment', 'company_confirmation')->where('status', 'proposed')
            ->orderBy('effective_from')->orderBy('id')->limit(50)->get()
            ->map(fn ($i) => ['type' => 'convention_change', 'id' => (int) $i->id, 'employee' => null, 'summary' => ['effective_from' => $i->effective_from?->toDateString()],
                'since' => $i->created_at?->toIso8601String(), 'link' => '/company/workforce/settings/convention'])
            ->values()->all();
    }
}
