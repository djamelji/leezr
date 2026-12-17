<?php

namespace App\Modules\Core\Documents\Home;

use App\Core\Documents\ReadModels\DocumentComplianceReadModel;
use App\Core\Home\HomeContext;
use App\Core\Home\HomePriority;
use App\Core\Home\HomePriorityProvider;

/**
 * ADR-776 — Documents contribution to the company home. Counts come from the compliance read
 * model (the source of the Documents space itself) ; each item opens the matching treatment.
 * Reviewing needs `documents.manage` ; expiry follow-up needs `documents.view` (same gates as
 * the tabs they open).
 */
class DocumentsHomePriorities implements \App\Core\Home\HomeSource, HomePriorityProvider
{
    public function appliesTo(\App\Core\Home\HomeContext $ctx): bool
    {
        return $ctx->can('documents.view');
    }

    public function priorities(HomeContext $home): array
    {
        if (! $this->appliesTo($home)) {
            return [];
        }

        $summary = DocumentComplianceReadModel::forCompany($home->company)['summary'] ?? [];
        $tab = fn (string $tab, array $query = []) => ['name' => 'company-documents-tab', 'params' => ['tab' => $tab]] + ($query ? ['query' => $query] : []);
        $items = [];

        // ADR-912 (U1) — documents to review are a decision of « À décider » (DocumentsDecisions), counted once.
        $items[] = HomePriority::make('documents_expired', (int) ($summary['expired'] ?? 0), 'error', 'tabler-file-alert', $tab('compliance', ['status' => 'expired']), 'documents');
        $items[] = HomePriority::make('documents_expiring', (int) ($summary['expiring_soon'] ?? 0), 'warning', 'tabler-file-time', $tab('compliance', ['status' => 'expiring']), 'documents');

        // ADR-953.6 — nothing required yet : ONE setup line (grouped in « Terminer la mise en service ») for who can set
        // the requirements, instead of empty compliance cards (hidden on the home while nothing is required)
        if ((int) ($summary['total'] ?? 0) === 0 && ($home->can('settings.manage') || $home->can('documents.configure'))) {
            $items[] = HomePriority::make('documents_requirements', 1, 'info', 'tabler-file-settings', ['name' => 'company-workforce-requirements'], 'documents');
        }

        return $items;
    }
}
