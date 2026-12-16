<?php

namespace App\Core\Theme;

/**
 * RELEASE-FIX-01 B (ChatGPT reception 2026-12-16) — a platform's own status colours may not silently bring back the
 * contrast failures the accessible palette removed. Mirror of statusContrast() in resources/js/core/theme/palette.js :
 * a status colour is read as text, so it must reach 4.5 : 1 on the panel, the page canvas, its own tonal tint (16 %
 * over the panel) and for the content on its filled form (white or the palette's ink).
 * The primary (main button, links, focus ring) follows the same rule : an explicit override below it is refused ; the
 * brand colour itself is never refused — the palette uses its nearest readable nuance (readablePrimary in palette.js).
 */
final class ThemePalettePolicy
{
    public const STATUS_KEYS = ['success', 'info', 'warning', 'error'];

    public const STATUS_MIN = 4.5;

    private const TONAL_OPACITY = 0.16;

    private const INK = '#1B1830';

    public const LEEZR_BRAND = '#5D50E6';

    /** R2.1 : the contrast checks of the derived tokens (paletteChecks in palette.js), enforced on save — including the
     * content on the contrasted panel (hero bands, on-brand hovers), whose colour is overridable. */
    public const DERIVED_CHECKS = ['muted-surface', 'muted-background', 'muted-inset', 'text-inset', 'primary-tint', 'on-contrast'];

    /** Mirror of BASE in palette.js : the generated canvas, panel and text of each mode. */
    private const BASE = [
        'light' => ['background' => '#F3F2F7', 'surface' => '#FFFFFF', 'text' => '#2F2B3D'], // R2.1 LEEZR ONE canvas
        'dark' => ['background' => '#25293C', 'surface' => '#2F3349', 'text' => '#E1DEF5'],
    ];

    /**
     * The status overrides that do not read : ["light.warning" => 2.04, …] (empty = compliant).
     *
     * @param  array<string, array<string, string>>  $palettes  cleaned overrides (ThemePayload::cleanPalettes)
     * @return array<string, float>
     */
    public static function statusViolations(array $palettes): array
    {
        $out = [];
        foreach (self::BASE as $mode => $base) {
            $o = $palettes[$mode] ?? [];
            $surface = $o['surface'] ?? $base['surface'];
            $background = $o['background'] ?? $base['background'];
            // the primary is the main button, the links and the focus ring : same rule (generated : compliant by construction)
            if (isset($o['primary']) && ($ratio = self::primaryContrast($o['primary'], $surface, $background)) < self::STATUS_MIN) {
                $out["{$mode}.primary"] = round($ratio, 2);
            }
            foreach (self::STATUS_KEYS as $key) {
                if (! isset($o[$key])) {
                    continue; // generated : compliant by construction
                }
                $ratio = self::statusContrast($o[$key], $surface, $background);
                if ($ratio < self::STATUS_MIN) {
                    $out["{$mode}.{$key}"] = round($ratio, 2);
                }
            }
        }

        return $out;
    }

    /**
     * R2.1 : mirror of derivedTokens() in palette.js — the tokens LEEZR ONE derives from the canvas, the panel, the
     * text and the primary of a mode (overrides included). Same formulas, same rounding (tests/Fixtures/theme-derived-tokens.json).
     *
     * @param  array<string, string>  $overrides  cleaned overrides of the mode
     * @return array{inset: string, line: string, muted: string, brand-tint: string, primary-on-tint: string, contrast: string, on-contrast: string}
     */
    public static function derivedTokens(string $mode, string $brand, array $overrides = []): array
    {
        $dark = $mode === 'dark';
        $base = self::BASE[$dark ? 'dark' : 'light'];
        $background = strtoupper($overrides['background'] ?? $base['background']);
        $surface = strtoupper($overrides['surface'] ?? $base['surface']);
        $text = strtoupper($overrides['text'] ?? $base['text']);
        $brand = preg_match('/^#[0-9A-Fa-f]{6}$/', $brand) ? strtoupper($brand) : self::LEEZR_BRAND;
        $primary = strtoupper($overrides['primary'] ?? self::readablePrimary($brand, $surface, $background));

        $inset = $dark ? self::mix($background, '#000000', 0.14) : self::mix($background, $text, 0.045);
        $line = self::mix($surface, $text, $dark ? 0.14 : 0.12);
        $muted = self::ensureContrast(self::mix($text, $surface, $dark ? 0.28 : 0.3), $dark ? $surface : $inset, 4.5);
        $brandTint = self::mix($surface, $primary, $dark ? 0.16 : 0.07);
        // the contrasted panel (auth desk, hero bands) and its content : the more readable of white and the mode's text
        $contrast = strtoupper($overrides['contrast'] ?? ($dark ? self::mix(self::mix($brand, '#07060C', 0.9), $background, 0.15) : self::mix($brand, '#0E0D17', 0.86)));
        $onContrast = self::contrast('#FFFFFF', $contrast) >= self::contrast($text, $contrast) ? '#FFFFFF' : $text;

        return [
            'inset' => $inset,
            'line' => $line,
            'muted' => $muted,
            'brand-tint' => $brandTint,
            'primary-on-tint' => self::ensureContrast($primary, $brandTint, 4.5),
            'contrast' => $contrast,
            'on-contrast' => $onContrast,
        ];
    }

    /**
     * R2.1 : the six derived checks of a mode (paletteChecks in palette.js), ratio rounded like the settings screen.
     *
     * @return array<string, float>
     */
    public static function derivedChecks(string $mode, string $brand, array $overrides = []): array
    {
        $base = self::BASE[$mode === 'dark' ? 'dark' : 'light'];
        $background = $overrides['background'] ?? $base['background'];
        $surface = $overrides['surface'] ?? $base['surface'];
        $text = $overrides['text'] ?? $base['text'];
        $d = self::derivedTokens($mode, $brand, $overrides);

        return [
            'muted-surface' => self::roundedContrast($d['muted'], $surface),
            'muted-background' => self::roundedContrast($d['muted'], $background),
            'muted-inset' => self::roundedContrast($d['muted'], $d['inset']),
            'text-inset' => self::roundedContrast($text, $d['inset']),
            'primary-tint' => self::roundedContrast($d['primary-on-tint'], $d['brand-tint']),
            'on-contrast' => self::roundedContrast($d['on-contrast'], $d['contrast']),
        ];
    }

    /**
     * R2.1 : the derived checks an override set breaks : ["light.muted-inset" => 4.12, …] (empty = compliant). Only a
     * mode with overrides can fail — the generated palette is compliant by construction.
     *
     * @param  array<string, array<string, string>>  $palettes  cleaned overrides (ThemePayload::cleanPalettes)
     * @return array<string, float>
     */
    public static function derivedViolations(string $brand, array $palettes): array
    {
        $out = [];
        foreach (array_keys(self::BASE) as $mode) {
            if (empty($palettes[$mode])) {
                continue;
            }
            foreach (self::derivedChecks($mode, $brand, $palettes[$mode]) as $key => $ratio) {
                if ($ratio < self::STATUS_MIN) {
                    $out["{$mode}.{$key}"] = $ratio;
                }
            }
        }

        return $out;
    }

    /** Mirror of readablePrimary() in palette.js. */
    public static function readablePrimary(string $color, string $surface, string $background): string
    {
        $chosen = strtoupper($color);
        if (self::roundedPrimaryContrast($chosen, $surface, $background) >= self::STATUS_MIN) {
            return $chosen;
        }
        $towards = self::luminance($surface) < 0.5 ? '#FFFFFF' : '#000000';
        for ($t = 0.02; $t <= 1; $t += 0.02) {
            $c = self::mix($color, $towards, $t);
            if (self::roundedPrimaryContrast($c, $surface, $background) >= self::STATUS_MIN) {
                return $c;
            }
        }

        return $towards;
    }

    /** Mirror of ensureContrast() in palette.js : the nearest nuance of $color reaching $ratio against $against. */
    public static function ensureContrast(string $color, string $against, float $ratio = 4.5): string
    {
        if (self::roundedContrast($color, $against) >= $ratio) {
            return strtoupper($color);
        }
        $towards = self::luminance($against) < 0.5 ? '#FFFFFF' : '#000000';
        for ($t = 0.04; $t <= 1; $t += 0.04) {
            $c = self::mix($color, $towards, $t);
            if (self::roundedContrast($c, $against) >= $ratio) {
                return $c;
            }
        }

        return $towards;
    }

    /** contrast() of palette.js : rounded to the hundredth like Math.round(x * 100) / 100. */
    public static function roundedContrast(string $a, string $b): float
    {
        return floor(self::contrast($a, $b) * 100 + 0.5) / 100;
    }

    private static function roundedPrimaryContrast(string $color, string $surface, string $background): float
    {
        $onFill = max(self::roundedContrast('#FFFFFF', $color), self::roundedContrast(self::INK, $color));

        return min(self::roundedContrast($color, $surface), self::roundedContrast($color, $background), $onFill);
    }

    public static function statusContrast(string $color, string $surface, string $background): float
    {
        $tint = self::mix($color, $surface, 1 - self::TONAL_OPACITY);
        $grounds = array_map(fn ($g) => self::contrast($color, $g), [$surface, $background, $tint]);
        $onFill = max(self::contrast('#FFFFFF', $color), self::contrast(self::INK, $color));

        return min([...$grounds, $onFill]);
    }

    public static function primaryContrast(string $color, string $surface, string $background): float
    {
        $onFill = max(self::contrast('#FFFFFF', $color), self::contrast(self::INK, $color));

        return min(self::contrast($color, $surface), self::contrast($color, $background), $onFill);
    }

    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private static function rgb(string $hex): array
    {
        $h = ltrim($hex, '#');

        return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(function ($c) {
            $c /= 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** Same as mix() in palette.js : rounded channels. */
    public static function mix(string $a, string $b, float $t): string
    {
        $x = self::rgb($a);
        $y = self::rgb($b);

        // Math.round : floor(v + 0.5) (PHP round() pre-rounds half values differently), clamped like toHex()
        return '#'.implode('', array_map(fn ($i) => sprintf('%02X', max(0, min(255, (int) floor($x[$i] + ($y[$i] - $x[$i]) * $t + 0.5)))), [0, 1, 2]));
    }
}
