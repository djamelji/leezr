<?php

namespace App\Modules\Workforce\Search;

use App\Core\Home\HomeContext;
use App\Core\Search\GlobalSearchSource;
use App\Core\Search\SearchTerm;
use App\Modules\Workforce\ReadModels\ContractRegisterReadModel;
use App\Modules\Workforce\Security\WorkforceAccess;

/**
 * ADR-935 — employment contracts through the register's read model : same rule as GET /workforce/contracts
 * (workforce.view AND workforce.contracts) and the reader's employee perimeter (WorkforceAccess).
 */
class ContractsGlobalSearchSource implements GlobalSearchSource
{
    public function key(): string
    {
        return 'contracts';
    }

    public function search(HomeContext $viewer, SearchTerm $term, int $limit): array
    {
        if (! $viewer->can('workforce.view') || ! $viewer->can('workforce.contracts')) {
            return [];
        }
        $request = $viewer->request;
        $visible = WorkforceAccess::hasViewAll($request, 'employee') ? null : WorkforceAccess::visibleEmployeeIds($request, 'employee');
        $page = ContractRegisterReadModel::list((int) $viewer->company->id, $visible, ['search' => $term->raw], $limit);

        return collect($page->items())->map(fn ($c) => [
            'id' => 'contract-'.$c['id'],
            'title' => (string) $c['employee_name'],
            'subtitle' => trim(strtoupper((string) ($c['contract_type'] ?? '')).(($c['job_role'] ?? null) ? ' · '.$c['job_role'] : ''), ' ·') ?: null,
            'icon' => 'tabler-file-certificate',
            'to' => ['name' => 'company-people-person-ref', 'params' => ['personRef' => $c['person_ref']]],
        ])->all();
    }
}
