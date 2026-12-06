<?php

namespace App\Modules\Core\People\Search;

use App\Core\Home\HomeContext;
use App\Core\Search\GlobalSearchSource;
use App\Core\Search\SearchTerm;
use App\Modules\Core\People\ReadModels\PeopleListReadModel;

/**
 * ADR-935 — people (accounts and HR files) through the directory's OWN read model : same entry rule as
 * GET /company/people (members.view | workforce.view), same facets, HR perimeter (ADR-767) and masked account
 * details (ADR-816). The term is matched on what the viewer may see (name, matricule, e-mail only with the details).
 */
class PeopleGlobalSearchSource implements GlobalSearchSource
{
    public function key(): string
    {
        return 'people';
    }

    public function search(HomeContext $viewer, SearchTerm $term, int $limit): array
    {
        if (! $viewer->can('members.view') && ! $viewer->can('workforce.view')) {
            return [];
        }
        $page = PeopleListReadModel::list($viewer->company, $viewer->user, ['search' => $term->raw], $limit, 1);

        // ADR-939 : former employees stay findable (history), after the others and said as such
        $rows = collect($page['data'])->sortBy(fn ($r) => ($r['view'] ?? 'in_post') === 'former' ? 1 : 0)->values()->all();

        return array_map(fn (array $r) => [
            'id' => (string) $r['person_ref'],
            'title' => (string) $r['name'],
            'subtitle' => in_array($r['situation'] ?? null, ['former', 'departing', 'arriving'], true)
                ? trim(__('people.situation.'.$r['situation'], ['date' => $r['situation_date'] ? \Carbon\Carbon::parse($r['situation_date'])->isoFormat('L') : '']).(($r['job_role'] ?? null) ? ' · '.$r['job_role'] : ''))
                : ($r['job_role'] ?? $r['department'] ?? null),
            'icon' => 'tabler-user',
            'to' => ['name' => 'company-people-person-ref', 'params' => ['personRef' => $r['person_ref']]],
        ], array_values(array_filter($rows, fn ($r) => ! empty($r['person_ref']))));
    }
}
