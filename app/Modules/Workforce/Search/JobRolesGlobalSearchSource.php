<?php

namespace App\Modules\Workforce\Search;

use App\Core\Home\HomeContext;
use App\Core\Search\GlobalSearchSource;
use App\Core\Search\SearchTerm;
use App\Core\Workforce\JobRole;

/** ADR-935 — the company's job functions (positions) : same rule as GET /workforce/job-roles (workforce.view). */
class JobRolesGlobalSearchSource implements GlobalSearchSource
{
    public function key(): string
    {
        return 'functions';
    }

    public function search(HomeContext $viewer, SearchTerm $term, int $limit): array
    {
        if (! $viewer->can('workforce.view')) {
            return [];
        }

        return JobRole::withoutGlobalScopes()->where('company_id', $viewer->company->id)->where('title', 'like', $term->like())
            ->with('department:id,name')->orderBy('title')->limit($limit)->get()
            ->map(fn (JobRole $r) => ['id' => 'job-role-'.$r->id, 'title' => (string) $r->title, 'subtitle' => $r->department?->name,
                'icon' => 'tabler-briefcase', 'to' => ['name' => 'company-role-jobs-id', 'params' => ['id' => $r->id]]]) // MF-5 : the job role page of the Rôles space
            ->all();
    }
}
