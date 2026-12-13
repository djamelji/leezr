<?php

namespace App\Core\Navigation;

use App\Core\Billing\CompanyEntitlements;
use App\Core\Models\Company;
use App\Core\Modules\ModuleGate;
use App\Core\Modules\ModuleManifest;
use App\Core\Modules\ModuleRegistry;
use RuntimeException;

/**
 * Single engine for navigation computation — both admin and company scopes.
 *
 * Pipeline (identical for both scopes):
 *  1. Collect manifests → filter active + visible
 *  2. Sort by sortOrder → flatMap navItems → NavItem VOs
 *  3. Filter: item-level plan (company only)
 *  4. Filter: item-level jobdomain (company only)
 *  5. Filter: permissions (backend = source of truth)
 *  6. Filter: excludePermission (hide if user HAS the permission)
 *  7. Filter: surface/roleLevel (company only)
 *  8. Build parent→child tree + cycle detection
 *  9. Group by resolved group key
 * 10. Prune: empty groups + non-clickable parents without children
 * 11. Sort within groups + validate unique keys
 *
 * Returns: [{key, titleKey, items: [{key, title, to, icon, permission, children}]}]
 */
class NavBuilder
{
    /**
     * Build grouped navigation for admin (platform) scope.
     *
     * @param  array|null  $permissions  Permission keys. null = bypass (super_admin).
     * @return array  [{key, titleKey, items: [...]}]
     */
    public static function forAdmin(?array $permissions = null): array
    {
        return static::build('admin', null, $permissions, null);
    }

    /**
     * Build grouped navigation for company scope.
     *
     * @param  array|null  $permissions  Permission keys. null = bypass (owner only).
     * @param  string      $roleLevel    'management' | 'operational'
     * @return array  [{key, titleKey, items: [...]}]
     */
    /**
     * @param  array<string, bool>|null  $facts  ADR-775 — personal facts about the requesting person
     *         (e.g. ['employment' => true]). An entry declaring `requires` is offered only when its
     *         fact holds : no « Mon activité » for someone who has no employee record. Null = facts
     *         unknown (builders without a person) → nothing is filtered on them.
     */
    public static function forCompany(Company $company, ?array $permissions = null, string $roleLevel = 'operational', ?array $facts = null): array
    {
        return static::composeSpaces(static::build('company', $company, $permissions, $roleLevel, $facts));
    }

    /**
     * ADR-775 — keys of every REACHABLE entry (leaves), whatever its space or placement. An intent
     * space with several items is one entry with sub-entries : callers reasoning on « what can this
     * user open » read the leaves.
     *
     * @return array<string>
     */
    public static function leafKeys(array $groups): array
    {
        $keys = [];
        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                $keys = array_merge($keys, empty($item['children']) ? [$item['key']] : array_column($item['children'], 'key'));
            }
        }

        return $keys;
    }

    /**
     * ADR-775 — presents the built groups as INTENT SPACES (rules in NavGroupRegistry). Pure
     * presentation of items ALREADY filtered (module, plan, jobdomain, permissions, role level) :
     * it never adds an item, never widens what the user can reach.
     *
     * Each group gains `placement` : 'nav' (side menu) or 'menu' (avatar menu).
     */
    private static function composeSpaces(array $groups): array
    {
        $hasManagement = false;
        foreach ($groups as $group) {
            if ((NavGroupRegistry::space($group['key'])['management'] ?? false) && ! empty($group['items'])) {
                $hasManagement = true;
            }
        }

        $out = [];
        foreach ($groups as $group) {
            $space = NavGroupRegistry::space($group['key']);
            if ($space === null) {
                $out[] = $group + ['placement' => 'nav']; // historical heading group, unchanged

                continue;
            }

            if ($space['personal'] ?? false) {
                // `with-management` : entry meant for a manager only (e.g. the personal home, which a
                // person without management entries already reaches through « Accueil »).
                $group['items'] = array_values(array_filter($group['items'], fn (array $i) => $hasManagement || ! in_array('with-management', $i['tags'] ?? [], true)));
                // Items tagged `avatar` always live in the avatar menu ; the others follow the user :
                // visible entries for a person without management entries, avatar menu otherwise.
                $menu = array_values(array_filter($group['items'], fn (array $i) => $hasManagement || in_array('avatar', $i['tags'] ?? [], true)));
                $nav = array_values(array_filter($group['items'], fn (array $i) => ! $hasManagement && ! in_array('avatar', $i['tags'] ?? [], true)));
                if ($nav !== []) {
                    $out[] = ['key' => $group['key'], 'titleKey' => '', 'placement' => 'nav', 'items' => $nav];
                }
                if ($menu !== []) {
                    $out[] = ['key' => $group['key'].'_menu', 'titleKey' => '', 'placement' => 'menu', 'items' => $menu];
                }

                continue;
            }

            $items = $group['items'];
            $labelKey = NavGroupRegistry::titleKey($group['key']);
            if (! empty($space['hub'])) {
                // ADR-781 (UX5) — a HUB space (Settings) : ONE entry opening its hub page. Its (already
                // filtered) entries stay in `children` (API contract unchanged) ; `hub` tells the menu to
                // render a single link — the hub page presents them by section and level.
                $items = [[
                    'key' => "space-{$group['key']}", 'title' => $group['key'], 'labelKey' => $labelKey,
                    'to' => ['name' => $space['hub']], 'icon' => $space['icon'], 'permission' => null, 'tags' => [],
                    'hub' => true, 'children' => self::flattenItems($items),
                ]];
            } elseif (count($items) > 1) {
                // ADR-962.34 — the modules' own name for the space when every entry declares the same one
                $declared = array_map(fn (array $i) => $i['spaceLabel'] ?? null, $items);
                if (! in_array(null, $declared, true) && count(array_unique($declared)) === 1) {
                    $labelKey = $declared[0];
                }
                $items = [[
                    'key' => "space-{$group['key']}", 'title' => $group['key'], 'labelKey' => $labelKey,
                    'to' => [], 'icon' => $space['icon'], 'permission' => null, 'tags' => [], 'children' => $items,
                ]];
            } elseif (($space['single'] ?? 'item') === 'space') {
                $items[0]['labelKey'] = $labelKey;
                $items[0]['icon'] = $space['icon'];
            }

            $out[] = ['key' => $group['key'], 'titleKey' => '', 'placement' => 'nav', 'items' => $items];
        }

        return $out;
    }

    /** @return array<int, array> leaves of a cleaned item tree, in order (hub entries). */
    private static function flattenItems(array $items): array
    {
        $out = [];
        foreach ($items as $i) {
            $children = $i['children'] ?? [];
            if (! empty($i['to'])) {
                $out[] = array_merge($i, ['children' => []]);
            }
            array_push($out, ...self::flattenItems($children));
        }

        return $out;
    }

    /**
     * Flat items for legacy cookie hydration (used by PlatformAuthController only).
     * Returns the same data as the old platformModuleNavItems() method.
     */
    public static function flatForAdmin(): array
    {
        $groups = static::forAdmin();
        $items = [];

        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                $items[] = [
                    'key' => $item['key'],
                    'title' => $item['title'],
                    'to' => $item['to'],
                    'icon' => $item['icon'],
                    'permission' => $item['permission'] ?? null,
                ];
            }
        }

        return $items;
    }

    /**
     * ADR-934 — the company menu entries a PROSPECTIVE company of a trade would get from a set of modules (JobDomain ›
     * Aperçu Company) : the same manifests, visibility and item-level trade filter as forCompany ; permissions are those of
     * the owner (everything the modules expose). Read-only, no company involved.
     *
     * @return list<array{key: string, title: string, group: ?string, module: string}>
     */
    public static function previewForModules(array $moduleKeys, string $jobdomainKey): array
    {
        return collect(ModuleRegistry::forScope('company'))
            ->filter(fn (ModuleManifest $m) => $m->visibility === 'visible' && in_array($m->key, $moduleKeys, true))
            ->sortBy('sortOrder')
            ->flatMap(fn (ModuleManifest $m) => collect($m->capabilities->navItems)->map(fn (array $data) => [NavItem::fromManifestArray($data, $m->sortOrder), $m->key]))
            ->filter(fn ($p) => $p[0]->jobdomains === null || in_array($jobdomainKey, $p[0]->jobdomains, true))
            ->map(fn ($p) => ['key' => $p[0]->key, 'title' => $p[0]->title, 'group' => $p[0]->group, 'module' => $p[1]])
            ->values()->all();
    }

    /**
     * Core pipeline — same for both scopes.
     */
    /**
     * ADR-935 — every entry the global search may offer to this user : the menu's reachable leaves (hub entries
     * included) and the modules' search-only entries, BOTH through the menu's filters. Each entry names its module.
     *
     * @return list<array{key: string, kind: string, to: array, icon: string, module: string, group: ?string}>
     */
    public static function searchEntriesForCompany(Company $company, ?array $permissions, string $roleLevel, ?array $facts): array
    {
        $moduleOf = [];
        foreach (ModuleRegistry::forScope('company') as $m) {
            foreach (array_merge($m->capabilities->navItems, $m->capabilities->searchEntries) as $i) {
                $moduleOf[$i['key']] = $m->key;
            }
        }
        $kinds = [];
        foreach (ModuleRegistry::forScope('company') as $m) {
            foreach ($m->capabilities->searchEntries as $i) {
                $kinds[$i['key']] = $i['kind'] ?? 'page';
            }
        }
        $out = [];
        foreach ([static::build('company', $company, $permissions, $roleLevel, $facts), static::build('company', $company, $permissions, $roleLevel, $facts, 'searchEntries')] as $groups) {
            foreach ($groups as $group) {
                foreach (static::flattenItems($group['items']) as $i) {
                    if (empty($i['to']) || ! isset($moduleOf[$i['key']])) {
                        continue;
                    }
                    $out[$i['key']] = ['key' => $i['key'], 'kind' => $kinds[$i['key']] ?? 'page', 'to' => $i['to'], 'icon' => $i['icon'],
                        'module' => $moduleOf[$i['key']], 'group' => $group['key']];
                }
            }
        }

        return array_values($out);
    }

    private static function build(string $scope, ?Company $company, ?array $permissions, ?string $roleLevel, ?array $facts = null, string $collection = 'navItems'): array
    {
        // 1. Collect manifests → filter active + visible
        $manifests = collect(ModuleRegistry::forScope($scope === 'admin' ? 'admin' : 'company'))
            ->filter(fn (ModuleManifest $m) => $m->visibility === 'visible')
            ->filter(fn (ModuleManifest $m) => ModuleGate::isActiveForScope($m->key, $company))
            ->sortBy('sortOrder');

        // 2. FlatMap navItems → NavItem VOs
        $items = $manifests->flatMap(function (ModuleManifest $m) use ($collection) {
            return collect($m->capabilities->{$collection})
                ->map(fn (array $data) => NavItem::fromManifestArray($data, $m->sortOrder));
        })->values()->all();

        // Validate unique keys early
        static::validateUniqueKeys($items);

        // LC-1.3 (ADR-967.9) — a fallback entry steps aside while the module offering the shared entry is active
        $activeKeys = $manifests->keys()->all();
        $items = array_values(array_filter($items, fn (NavItem $item) => $item->unlessModule === null || ! in_array($item->unlessModule, $activeKeys, true)));

        // 3. Filter: item-level plan (company only)
        if ($company) {
            $planKey = CompanyEntitlements::planKey($company);
            $items = array_filter($items, function (NavItem $item) use ($planKey) {
                if ($item->plans === null) {
                    return true;
                }

                return in_array($planKey, $item->plans, true);
            });
        }

        // 4. Filter: item-level jobdomain (company only)
        // ADR-167a: jobdomain_key is always present — no null check needed
        if ($company) {
            $jobdomainKey = $company->jobdomain_key;
            $items = array_filter($items, function (NavItem $item) use ($jobdomainKey) {
                if ($item->jobdomains === null) {
                    return true;
                }

                return in_array($jobdomainKey, $item->jobdomains, true);
            });
        }

        // 5. Filter: permissions (backend = source of truth)
        //    null = owner/super_admin bypass (sees everything)
        //    [] = no permissions (sees only items without permission requirement)
        if ($permissions !== null) {
            $permissionSet = array_flip($permissions);
            $items = array_filter($items, function (NavItem $item) use ($permissionSet, $facts) {
                if ($item->orRequires !== null && $facts !== null && ($facts[$item->orRequires] ?? false) === true) {
                    return true; // ADR-982 (D4) : the person's own fact offers it too
                }
                // `permission` is a hard AND requirement (the user MUST hold it).
                // ADR-690: when BOTH `permission` and `anyPermission` are set they compose —
                // `permission` (AND) must pass and at least one `anyPermission` key (OR) must pass.
                // This expresses the real usability of a space, e.g. Leave management needs
                // leave_request (route gate) AND one of leave_view_all/leave_approve (unfiltered list).
                if ($item->permission !== null && ! isset($permissionSet[$item->permission])) {
                    return false;
                }
                foreach ($item->allPermissions ?? [] as $perm) { // ADR-781 : every listed permission
                    if (! isset($permissionSet[$perm])) {
                        return false;
                    }
                }

                // ADR-601: `anyPermission` — visible if the user holds AT LEAST ONE of the keys
                // (used by multi-capability hubs like Operations so holders of view_ai OR
                // view_usage_monitoring can reach the Usage & Consumption page).
                if ($item->anyPermission !== null) {
                    foreach ($item->anyPermission as $perm) {
                        if (isset($permissionSet[$perm])) {
                            return true;
                        }
                    }

                    return false;
                }

                // Only a (satisfied) `permission` or no requirement at all.
                return true;
            });
        }

        // 6. Filter: excludePermission (hides item if user HAS the specified permission)
        //    Applies even to bypass users (permissions=null → has all permissions → excluded)
        $items = array_filter($items, function (NavItem $item) use ($permissions) {
            if ($item->excludePermission === null) {
                return true;
            }

            // Bypass users have all permissions → exclude
            if ($permissions === null) {
                return false;
            }

            $permSet = array_flip($permissions);

            return ! isset($permSet[$item->excludePermission]);
        });

        // 6b. Filter: personal facts (ADR-775) — only when the caller knows the person.
        if ($facts !== null) {
            // ADR-962.8 (H3) — « Mon espace » needs something of the person's own beyond the profile
            $facts['personal_space'] ??= collect($facts)->except('profile')->contains(true);
            $items = array_filter($items, fn (NavItem $item) => $item->requires === null || ($facts[$item->requires] ?? false) === true);
        }

        // 7. Filter: surface/roleLevel (company only)
        if ($roleLevel !== null) {
            $items = array_filter($items, function (NavItem $item) use ($roleLevel) {
                // Structure items hidden from operational
                if ($item->surface === 'structure' && $roleLevel !== 'management') {
                    return false;
                }

                // Operational-only items hidden from management
                if ($item->operationalOnly && $roleLevel === 'management') {
                    return false;
                }

                return true;
            });
        }

        $items = array_values($items);

        // 8. Build parent→child tree
        $tree = static::buildTree($items);

        // 9. Group by resolved group key
        $grouped = [];

        foreach ($tree as $node) {
            $groupKey = static::resolveGroup($node['_item'], $scope);

            if (!isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'key' => $groupKey,
                    'titleKey' => static::groupTitleKey($groupKey),
                    'items' => [],
                ];
            }

            $grouped[$groupKey]['items'][] = $node;
        }

        // 10. Prune: empty groups + non-clickable parents without children
        $grouped = static::pruneGroups($grouped);

        // 10b. Sort groups by the canonical order from NavGroupRegistry (single source of truth,
        //      both scopes). Unregistered groups are appended last (and flagged by the contract test).
        // ADR-820 : le profil d'expérience du JobDomain (configuré dans Platform) met d'abord ses groupes
        // métier et ses points d'entrée ; il n'ajoute ni ne retire aucune entrée (droits et modules inchangés).
        $experience = $company ? (array) (\App\Core\Jobdomains\Jobdomain::where('key', $company->jobdomain_key)->first()?->experience ?? []) : [];
        $groupOrder = NavGroupRegistry::orderedKeys($scope);
        if (! empty($experience['group_order'])) {
            $groupOrder = array_values(array_unique(array_merge(array_values($experience['group_order']), $groupOrder)));
        }
        $grouped = static::sortGroupsByOrder($grouped, $groupOrder);
        $entryRank = array_flip(array_values($experience['entry_points'] ?? []));

        // 11. Sort within groups + clean output
        $result = [];

        foreach ($grouped as $group) {
            $sortedItems = collect($group['items'])
                ->sortBy(fn (array $node) => isset($entryRank[$node['key']]) ? -1000 + $entryRank[$node['key']] : $node['_sort'])
                ->map(fn (array $node) => static::cleanNode($node))
                ->values()
                ->all();

            if (!empty($sortedItems)) {
                $result[] = [
                    'key' => $group['key'],
                    'titleKey' => $group['titleKey'],
                    'items' => $sortedItems,
                ];
            }
        }

        return $result;
    }

    // ─── Tree ─────────────────────────────────────────────────

    /**
     * Build parent→child tree. Cycle detection via chain walk.
     * Orphan parents (parent filtered out): child promoted to root.
     */
    private static function buildTree(array $items): array
    {
        $map = [];

        foreach ($items as $item) {
            $map[$item->key] = [
                '_item' => $item,
                '_sort' => $item->sort,
                'key' => $item->key,
                'title' => $item->title,
                'to' => $item->to,
                'icon' => $item->icon,
                'permission' => $item->permission,
                'children' => [],
            ];
        }

        // Detect cycles before building tree
        $parentMap = [];

        foreach ($items as $item) {
            if ($item->parent !== null) {
                $parentMap[$item->key] = $item->parent;
            }
        }

        foreach ($parentMap as $key => $parent) {
            static::detectCycle($key, $parentMap);
        }

        // Assign children
        $roots = [];

        foreach ($items as $item) {
            if ($item->parent !== null && isset($map[$item->parent])) {
                $map[$item->parent]['children'][] = &$map[$item->key];
            } else {
                $roots[] = &$map[$item->key];
            }
        }

        return $roots;
    }

    /**
     * Detect cycles in parent chain. Walk from startKey up the chain.
     * Throws RuntimeException on loop.
     */
    private static function detectCycle(string $startKey, array $parentMap): void
    {
        $visited = [];
        $current = $startKey;

        while (isset($parentMap[$current])) {
            if (isset($visited[$current])) {
                throw new RuntimeException(
                    "Navigation cycle detected: {$startKey} → " . implode(' → ', array_keys($visited)) . " → {$current}"
                );
            }

            $visited[$current] = true;
            $current = $parentMap[$current];
        }
    }

    // ─── Grouping ─────────────────────────────────────────────

    /**
     * Resolve group key for an item. Explicit group takes priority.
     * Otherwise derived from scope/surface.
     */
    private static function resolveGroup(NavItem $item, string $scope): string
    {
        if ($item->group !== null) {
            return $item->group;
        }

        if ($scope === 'admin') {
            return 'management';
        }

        // Company scope: derive from surface. ADR-775 : a business module (surface `operations`)
        // joins the « Activité » space without declaring anything — whatever the jobdomain.
        if ($item->surface === 'operations') {
            return 'activity';
        }

        // ADR-635 (W-A) : les entrées RH (surface 'hr') rejoignent le groupe « Ressources humaines ».
        // Tout futur module déclarant surface:'hr' y sera automatiquement regroupé.
        if ($item->surface === 'hr') {
            return 'hr';
        }

        return 'company';
    }

    /**
     * Group title keys — delegated to NavGroupRegistry (i18n keys, NOT hardcoded strings).
     */
    private static function groupTitleKey(string $groupKey): string
    {
        return NavGroupRegistry::titleKey($groupKey);
    }

    /**
     * Sort groups by explicit order array. Groups not in the order array
     * are appended at the end in their original order.
     */
    private static function sortGroupsByOrder(array $groups, array $order): array
    {
        $orderMap = array_flip($order);
        $max = count($order);

        uksort($groups, function (string $a, string $b) use ($orderMap, $max) {
            $posA = $orderMap[$a] ?? ($max + 1);
            $posB = $orderMap[$b] ?? ($max + 1);

            return $posA <=> $posB;
        });

        return $groups;
    }

    // ─── Pruning ──────────────────────────────────────────────

    /**
     * Prune empty groups and non-clickable parents without children.
     */
    private static function pruneGroups(array $groups): array
    {
        foreach ($groups as $key => &$group) {
            $group['items'] = static::pruneTree($group['items']);

            if (empty($group['items'])) {
                unset($groups[$key]);
            }
        }

        return $groups;
    }

    /**
     * Prune rules:
     * - Non-clickable parent (empty to) with 0 children → removed
     * - Clickable parent with 0 children → kept (regular nav item)
     * - Non-clickable parent with children → kept as parent
     */
    private static function pruneTree(array $nodes): array
    {
        $result = [];

        foreach ($nodes as $node) {
            // Recursively prune children
            $node['children'] = static::pruneTree($node['children']);

            // Non-clickable parent with no children → prune
            if (empty($node['to']) && empty($node['children'])) {
                continue;
            }

            $result[] = $node;
        }

        return $result;
    }

    // ─── Validation ───────────────────────────────────────────

    private static function validateUniqueKeys(array $items): void
    {
        $seen = [];

        foreach ($items as $item) {
            if (isset($seen[$item->key])) {
                throw new RuntimeException("Duplicate nav key: '{$item->key}'");
            }

            $seen[$item->key] = true;
        }
    }

    // ─── Output cleaning ──────────────────────────────────────

    /**
     * Clean internal fields from a tree node for JSON output.
     */
    private static function cleanNode(array $node): array
    {
        $children = collect($node['children'])
            ->sortBy('_sort')
            ->map(fn (array $child) => static::cleanNode($child))
            ->values()
            ->all();

        return [
            'key' => $node['key'],
            'title' => $node['title'],
            'to' => $node['to'],
            'icon' => $node['icon'],
            'permission' => $node['permission'],
            'tags' => isset($node['_item']) ? ($node['_item']->tags ?? []) : [],
            'children' => $children,
        ] + (isset($node['_item']) && $node['_item']->settings ? ['settings' => $node['_item']->settings] : [])
          + (isset($node['_item']) && $node['_item']->spaceLabel ? ['spaceLabel' => $node['_item']->spaceLabel] : []);
    }
}
