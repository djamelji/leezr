<?php

namespace App\Core\Modules;

/**
 * Immutable value object representing a module's declared capabilities.
 */
final class Capabilities
{
    public function __construct(
        public readonly array $navItems = [],
        public readonly array $routeNames = [],
        public readonly ?string $middlewareKey = null,
        public readonly array $headerWidgets = [],
        public readonly array $settingsPanels = [],
        public readonly array $footerLinks = [],
        /** ADR-775 — contextual actions contributed to an intent space (see ActionBuilder). */
        public readonly array $actions = [],
        /** ADR-776 — classes implementing App\Core\Home\HomePriorityProvider (« À traiter » on the home). */
        public readonly array $priorityProviders = [],
        /** ADR-778 — classes implementing App\Core\Documents\Search\DocumentSearchSource. */
        public readonly array $documentSearchSources = [],
        /** ADR-912 (U1) — classes implementing App\Core\Decisions\DecisionProvider (« À décider »). */
        public readonly array $decisionProviders = [],
        /**
         * ADR-935 — entries only the global search offers (contextual pages, form-opening actions) : NavItem shape
         * + `kind` (page|action) ; filtered by the SAME pipeline as the menu (module, plan, trade, permissions,
         * personal facts, role level).
         */
        public readonly array $searchEntries = [],
        /** ADR-935 — classes implementing App\Core\Search\GlobalSearchSource (authorised business data). */
        public readonly array $globalSearchSources = [],
    ) {}

    public function toArray(): array
    {
        return [
            'nav_items' => $this->navItems,
            'route_names' => $this->routeNames,
            'middleware_key' => $this->middlewareKey,
            'header_widgets' => $this->headerWidgets,
            'settings_panels' => $this->settingsPanels,
            'footer_links' => $this->footerLinks,
            'actions' => $this->actions,
            'priority_providers' => $this->priorityProviders,
            'document_search_sources' => $this->documentSearchSources,
            'decision_providers' => $this->decisionProviders,
            'search_entries' => $this->searchEntries,
            'global_search_sources' => $this->globalSearchSources,
        ];
    }
}
