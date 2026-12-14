<?php

namespace App\Modules\Platform\Settings;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class PlatformSettingsModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'platform.settings',
            name: 'Settings',
            description: 'Platform-wide settings: appearance, theme, sessions, general',
            surface: 'structure',
            sortOrder: 90,
            capabilities: new Capabilities(
                navItems: [
                    [
                        'key' => 'settings',
                        'title' => 'Settings',
                        'to' => ['name' => 'platform-settings-tab', 'params' => ['tab' => 'general']],
                        'icon' => 'tabler-settings',
                        // ADR-897 — the menu entry follows the page (any of its tabs), as the route meta (ADR-801)
                        'anyPermission' => ['manage_theme_settings', 'manage_session_settings', 'manage_maintenance', 'manage_notifications', 'manage_markets', 'manage_translations', 'view_markets', 'publish_market_rules'], // ADR-962.63 : market readers reach Paramètres › International › Marchés (the only page they see there)
                        'group' => 'system', // M-C.3 : Système = Accès, Opérations, Paramètres (5 groups)
                        'sort' => 71,
                    ],
                ],
                routeNames: ['platform-settings-tab', 'platform-account-tab'],
            ),
            permissions: [
                ['key' => 'manage_theme_settings', 'label' => 'Manage Theme Settings'],
                ['key' => 'manage_session_settings', 'label' => 'Manage Session Settings'],
                ['key' => 'manage_maintenance', 'label' => 'Manage Maintenance Mode'],
            ],
            bundles: [
                [
                    'key' => 'settings.appearance',
                    'label' => 'Appearance',
                    'hint' => 'Manage global UI theme appearance settings.',
                    'permissions' => ['manage_theme_settings'],
                ],
                [
                    'key' => 'settings.sessions',
                    'label' => 'Sessions',
                    'hint' => 'Configure session governance (timeout, keepalive, warnings).',
                    'permissions' => ['manage_session_settings'],
                ],
                [
                    'key' => 'settings.maintenance',
                    'label' => 'Maintenance',
                    'hint' => 'Control maintenance mode, IP allowlist, and public page content.',
                    'permissions' => ['manage_maintenance'],
                ],
            ],
            scope: 'admin',
            type: 'internal',
        );
    }
}
