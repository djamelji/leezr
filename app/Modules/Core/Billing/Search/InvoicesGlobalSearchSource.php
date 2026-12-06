<?php

namespace App\Modules\Core\Billing\Search;

use App\Core\Billing\Invoice;
use App\Core\Home\HomeContext;
use App\Core\Search\GlobalSearchSource;
use App\Core\Search\SearchTerm;

/** ADR-935 — the company's issued invoices : same rule as GET /billing/invoices (billing.manage, finalised only). */
class InvoicesGlobalSearchSource implements GlobalSearchSource
{
    public function key(): string
    {
        return 'invoices';
    }

    public function search(HomeContext $viewer, SearchTerm $term, int $limit): array
    {
        if (! $viewer->can('billing.manage')) {
            return [];
        }

        return Invoice::where('company_id', $viewer->company->id)->whereNotNull('finalized_at')->where('number', 'like', $term->like())
            ->latest('issued_at')->limit($limit)->get(['id', 'number', 'amount', 'currency', 'status', 'issued_at'])
            ->map(fn (Invoice $i) => ['id' => 'invoice-'.$i->id, 'title' => (string) $i->number,
                'subtitle' => $i->issued_at?->toDateString(), 'icon' => 'tabler-file-invoice', 'status' => $i->status,
                'to' => ['name' => 'company-billing-invoices-id', 'params' => ['id' => $i->id]]])
            ->all();
    }
}
