<?php

namespace App\Modules\Platform\Markets;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class MarketsModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'platform.markets',
            name: 'Markets',
            description: 'International market governance — markets, legal statuses, languages, FX rates',
            surface: 'structure',
            sortOrder: 12,
            capabilities: new Capabilities(
                navItems: [
                    // ADR-919 — no autonomous referentials entry : conventions are read and reviewed in JobDomain › Conventions
                    // ADR-962.62 (H5.3c) — Markets = territorial and regulatory frame : a Governance entry (was Paramètres ›
                    // International) ; list → market file (general, legal, languages, rules, companies)
                    ['key' => 'markets', 'title' => 'Markets', 'to' => ['name' => 'platform-markets'], 'icon' => 'tabler-world', 'anyPermission' => ['view_markets', 'manage_markets', 'publish_market_rules'], 'group' => 'governance', 'sort' => 58],
                ],
                routeNames: ['platform-markets', 'platform-international-tab', 'platform-markets-key', 'platform-settings-tab', 'platform-workforce-referentials'],
            ),
            permissions: [
                ['key' => 'manage_markets', 'label' => 'Manage markets, languages, legal statuses & FX rates'],
                // ADR-897 — read-only access to Markets and their dated rules ; validating a proposed rule version is a
                // distinct right (four-eyes rule) — neither is ever offered automatically to an existing role
                ['key' => 'view_markets', 'label' => 'View markets and their dated rules (read only)'],
                ['key' => 'publish_market_rules', 'label' => 'Validate and publish a proposed Market rule version'],
                ['key' => 'view_workforce_referentials', 'label' => 'View the Workforce referentials (read only)'],
                // C1 (ADR-907, D39) — legal review of rule versions and convention rules : a DESIGNATED reviewer only
                // (explicit role grant ; the super-admin bypass never counts as a legal review)
                ['key' => 'review_market_rules_legal', 'label' => 'Legal review of Market rule versions and convention rules (designated reviewer)'],
            ],
            bundles: [
                [
                    'key' => 'markets.governance',
                    'label' => 'Market Governance',
                    'hint' => 'Manage markets, languages, legal statuses & FX rates.',
                    'permissions' => ['manage_markets'],
                ],
                [
                    'key' => 'markets.readonly',
                    'label' => 'Market & Workforce referentials (read only)',
                    'hint' => 'Read Markets, their dated rules and the Workforce referentials, without changing them.',
                    'permissions' => ['view_markets', 'view_workforce_referentials'],
                ],
                [
                    'key' => 'markets.rules_publisher',
                    'label' => 'Market rules publisher',
                    'hint' => 'Validate (or reject) a Market rule version prepared by another operator.',
                    'permissions' => ['view_markets', 'publish_market_rules'],
                ],
                [
                    'key' => 'markets.legal_review',
                    'label' => 'Legal reviewer',
                    'hint' => 'Review a published rule version or a convention rule against its legal source ; a rule is « validated » only after this review.',
                    'permissions' => ['view_markets', 'review_market_rules_legal'],
                ],
            ],
            scope: 'admin',
            type: 'internal',
            visibility: 'visible',
        );
    }
}
