<?php

namespace App\Core\Navigation;

/**
 * Immutable value object for a single navigation item.
 *
 * Created from module manifest navItem arrays via fromManifestArray().
 * Carries all metadata needed by the NavBuilder pipeline:
 * filtering (permission, surface, plans, jobdomains, roleLevel),
 * grouping (group), nesting (parent), and ordering (sort).
 */
final class NavItem
{
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly array $to,
        public readonly string $icon,
        public readonly ?string $permission = null,
        public readonly ?array $anyPermission = null,
        public readonly ?string $surface = null,
        public readonly bool $operationalOnly = false,
        public readonly ?string $group = null,
        public readonly ?string $parent = null,
        public readonly ?array $jobdomains = null,
        public readonly ?array $plans = null,
        public readonly ?array $tags = null,
        public readonly int $sort = 0,
        public readonly ?string $excludePermission = null,
        /** ADR-775 — personal FACT the entry needs (e.g. `employment`) ; see NavBuilder::forCompany(). */
        public readonly ?string $requires = null,
        /**
         * ADR-781 (UX5) — how the entry is presented in the Settings hub :
         * ['section' => company|organization|access|work|documents|billing|automation,
         *  'level' => essential|regular|advanced, 'status' => optional status probe key].
         */
        public readonly ?array $settings = null,
        /** ADR-781 — extra permissions that must ALL be held (mirrors a target page's guards). */
        public readonly ?array $allPermissions = null,
        /**
         * ADR-962.34 (H4.2) — the name a module gives to the intent space it joins (a translation key, e.g.
         * `nav.groups.logistics`). Used only when SEVERAL entries share the space and they all declare the same name ;
         * otherwise the generic space label stays. The Core reads a key, it knows no business.
         */
        public readonly ?string $spaceLabel = null,
        /**
         * LC-1.3 (ADR-967.9) — the entry is a FALLBACK : hidden while this other module is active (that module then
         * offers the shared entry). Lets two independent modules share one menu entry without either becoming
         * unreachable when the other is switched off. The Core reads a module key, it knows no business.
         */
        public readonly ?string $unlessModule = null,
        /**
         * ADR-982 (D4) — personal FACT that ALSO offers the entry when its permissions do not (e.g. an archive delivered to
         * the person). Read only when the person is known ; without facts, the permissions alone decide. A convenience :
         * the routes behind it keep their own checks.
         */
        public readonly ?string $orRequires = null,
    ) {}

    public static function fromManifestArray(array $data, int $moduleSortOrder = 0): self
    {
        return new self(
            key: $data['key'],
            title: $data['title'],
            to: $data['to'] ?? [],
            icon: $data['icon'] ?? 'tabler-puzzle',
            permission: $data['permission'] ?? null,
            anyPermission: $data['anyPermission'] ?? null,
            surface: $data['surface'] ?? null,
            operationalOnly: $data['operationalOnly'] ?? false,
            group: $data['group'] ?? null,
            parent: $data['parent'] ?? null,
            jobdomains: $data['jobdomains'] ?? null,
            plans: $data['plans'] ?? null,
            tags: $data['tags'] ?? null,
            sort: $data['sort'] ?? $moduleSortOrder,
            excludePermission: $data['excludePermission'] ?? null,
            requires: $data['requires'] ?? null,
            settings: $data['settings'] ?? null,
            allPermissions: $data['allPermissions'] ?? null,
            spaceLabel: $data['spaceLabel'] ?? null,
            unlessModule: $data['unlessModule'] ?? null,
            orRequires: $data['orRequires'] ?? null,
        );
    }

    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'title' => $this->title,
            'to' => $this->to,
            'icon' => $this->icon,
            'permission' => $this->permission,
            'surface' => $this->surface,
            'operationalOnly' => $this->operationalOnly,
            'group' => $this->group,
            'parent' => $this->parent,
            'jobdomains' => $this->jobdomains,
            'plans' => $this->plans,
            'tags' => $this->tags,
            'sort' => $this->sort,
            'settings' => $this->settings,
        ];
    }

    public function isClickable(): bool
    {
        return !empty($this->to);
    }
}
