<?php

namespace App\Core\Search;

use App\Core\Home\HomeContext;
use App\Core\Modules\ModuleGate;
use App\Core\Modules\ModuleRegistry;
use App\Core\Navigation\ActionBuilder;
use App\Core\Navigation\NavBuilder;

/**
 * ADR-935 — Company global search. ONE place assembles :
 *   - entries  : pages and actions the user can open — the menu's own pipeline (NavBuilder / ActionBuilder) plus the
 *                modules' search-only entries ; computed per request, never cached across permission changes ;
 *   - data     : rows from the `globalSearchSources` of the ACTIVE modules, each source authorising its rows.
 * No index, no second permission system : what is reachable through the menu and the list endpoints is what is found.
 */
final class GlobalSearch
{
    public const PER_SOURCE = 5;

    /** @return list<array{key: string, kind: string, to: array, icon: string, module: string, group: ?string}> */
    public static function entries(HomeContext $viewer): array
    {
        $company = $viewer->company;
        $user = $viewer->user;
        $membership = $user->membershipFor($company);
        $roleLevel = ($user->isOwnerOf($company) || $membership?->isAdmin()) ? 'management' : 'operational'; // same rule as NavController
        $facts = \App\Modules\Core\Members\ReadModels\PersonalSpaceReadModel::get($company, $user)['capabilities'];

        $entries = NavBuilder::searchEntriesForCompany($company, $viewer->permissions(), $roleLevel, $facts);
        $moduleOfAction = [];
        foreach (ModuleRegistry::forScope('company') as $m) {
            foreach ($m->capabilities->actions as $a) {
                $moduleOfAction[$a['key']] = $m->key;
            }
        }
        // ADR-775 actions : only those that open a screen by themselves (a person-context action needs its subject).
        foreach (ActionBuilder::forCompany($company, $viewer->permissions()) as $a) {
            if (! empty($a['to']) && ($a['context'] ?? 'space') === 'space') {
                $entries[] = ['key' => $a['key'], 'kind' => 'action', 'to' => $a['to'], 'icon' => $a['icon'], 'module' => $moduleOfAction[$a['key']] ?? null, 'group' => $a['space']];
            }
        }

        return $entries;
    }

    /** @return list<array{key: string, rows: list<array>}> */
    public static function data(HomeContext $viewer, SearchTerm $term): array
    {
        if (! $term->usable()) {
            return [];
        }
        $groups = [];
        foreach (ModuleRegistry::forScope('company') as $manifest) {
            if ($manifest->capabilities->globalSearchSources === [] || ! ModuleGate::isActive($viewer->company, $manifest->key)) {
                continue;
            }
            foreach ($manifest->capabilities->globalSearchSources as $class) {
                /** @var GlobalSearchSource $source */
                $source = app($class);
                try {
                    $rows = array_slice($source->search($viewer, $term, self::PER_SOURCE), 0, self::PER_SOURCE);
                } catch (\Throwable $e) {
                    report($e); // a failing source never breaks the search, and never reveals anything

                    continue;
                }
                if ($rows !== []) {
                    $groups[] = ['key' => $source->key(), 'module' => $manifest->key, 'rows' => array_values($rows)];
                }
            }
        }

        return $groups;
    }
}
