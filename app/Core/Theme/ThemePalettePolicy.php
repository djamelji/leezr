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

    /** Mirror of BASE in palette.js : the generated canvas and panel of each mode. */
    private const BASE = [
        'light' => ['background' => '#F3F2F7', 'surface' => '#FFFFFF'], // R2.1 LEEZR ONE canvas
        'dark' => ['background' => '#25293C', 'surface' => '#2F3349'],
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
    private static function mix(string $a, string $b, float $t): string
    {
        $x = self::rgb($a);
        $y = self::rgb($b);

        return '#'.implode('', array_map(fn ($i) => sprintf('%02X', (int) round($x[$i] + ($y[$i] - $x[$i]) * $t)), [0, 1, 2]));
    }
}
