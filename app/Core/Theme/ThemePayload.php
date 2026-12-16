<?php

namespace App\Core\Theme;

/**
 * Immutable value object representing the UI theme configuration
 * delivered to the frontend via /me and /login responses.
 */
final class ThemePayload
{
    public function __construct(
        public readonly string $theme,
        public readonly string $skin,
        public readonly string $primaryColor,
        public readonly string $primaryDarkenColor,
        public readonly string $layout,
        public readonly bool $navCollapsed,
        public readonly bool $semiDark,
        public readonly bool $navbarBlur,
        public readonly string $contentWidth,
        // MF-6 : per-mode overrides of the generated palettes ({light: {token: #hex}, dark: {…}}) — only what the
        // platform chose ; the rest is generated from the brand colour (resources/js/core/theme/palette.js)
        public readonly array $palettes = [],
        // MF-6 : public URLs of the logo for light / dark backgrounds (null : the text wordmark)
        public readonly array $logos = ['light' => null, 'dark' => null],
        // MF-6 : status colours — 'legacy' (shipped) or 'accessible' (proposal, owner's validation)
        public readonly string $statusColors = 'legacy',
    ) {}

    /** The tokens a platform may set per mode (mirror of PALETTE_TOKENS in palette.js). */
    public const PALETTE_TOKENS = ['primary', 'background', 'surface', 'contrast', 'text', 'border', 'success', 'info', 'warning', 'error'];

    /** Keeps valid overrides only (#RRGGBB, known token, light/dark). */
    public static function cleanPalettes(mixed $palettes): array
    {
        $out = [];
        foreach (['light', 'dark'] as $mode) {
            $kept = [];
            foreach ((array) (is_array($palettes) ? ($palettes[$mode] ?? []) : []) as $token => $hex) {
                if (in_array($token, self::PALETTE_TOKENS, true) && is_string($hex) && preg_match('/^#[0-9A-Fa-f]{6}$/', $hex)) {
                    $kept[$token] = strtoupper($hex);
                }
            }
            if ($kept) {
                $out[$mode] = $kept;
            }
        }

        return $out;
    }

    public static function defaults(): self
    {
        // ADR-332: Read platform colors from PlatformSetting when available.
        // Uses first() instead of instance() to avoid singleton violation in tests.
        $primary = '#5D50E6';
        $darken = '#4C40D0';

        try {
            $settings = \App\Platform\Models\PlatformSetting::query()->first();

            if ($settings) {
                $primary = $settings->theme['primary_color'] ?? $primary;
                $darken = $settings->theme['primary_darken_color'] ?? $darken;
            }
        } catch (\Throwable) {
            // During migrations or tests without DB — use hardcoded fallback
        }

        return new self(
            theme: 'system',
            skin: 'default',
            primaryColor: $primary,
            primaryDarkenColor: $darken,
            layout: 'vertical',
            navCollapsed: false,
            semiDark: false,
            navbarBlur: true,
            contentWidth: 'boxed',
        );
    }

    public function toArray(): array
    {
        return [
            'theme' => $this->theme,
            'skin' => $this->skin,
            'primary_color' => $this->primaryColor,
            'primary_darken_color' => $this->primaryDarkenColor,
            'layout' => $this->layout,
            'nav_collapsed' => $this->navCollapsed,
            'semi_dark' => $this->semiDark,
            'navbar_blur' => $this->navbarBlur,
            'content_width' => $this->contentWidth,
            'palettes' => (object) $this->palettes,
            'logos' => $this->logos,
            'status_colors' => $this->statusColors,
        ];
    }
}
