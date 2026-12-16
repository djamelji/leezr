<?php

namespace App\Core\Typography;

use Illuminate\Support\Facades\Vite;

/**
 * R2.1 LEEZR ONE — the font families shipped WITH the application (resources/fonts/…, OFL), served as local families of
 * the existing Typography setting : no CDN, no Google Fonts, no upload needed. Vite copies the files into the build
 * with a content hash (resources/js/main.js references them), so the URLs are immutable and served as static files.
 *
 * Inter is the interface font by default — only when the platform has not chosen a family (TypographyResolverService).
 * A family whose files are absent or not built resolves to nothing : the interface keeps its fallback stack.
 */
final class BundledFontFamilies
{
    /** The family used when the platform has not chosen one. */
    public const DEFAULT_SLUG = 'inter';

    /**
     * @var array<string, array{name: string, faces: list<array{file: string, weight: string, style: string, preload: bool}>}>
     */
    private const FAMILIES = [
        'inter' => [
            'name' => 'Inter',
            // one variable file per style covers every weight (100–900) and latin + latin-ext (resources/fonts/inter/README.md)
            'faces' => [
                ['file' => 'resources/fonts/inter/InterVariable.woff2', 'weight' => '100 900', 'style' => 'normal', 'preload' => true],
                ['file' => 'resources/fonts/inter/InterVariable-Italic.woff2', 'weight' => '100 900', 'style' => 'italic', 'preload' => false],
            ],
        ],
    ];

    public static function has(?string $slug): bool
    {
        return $slug !== null && isset(self::FAMILIES[$slug]);
    }

    public static function name(string $slug): ?string
    {
        return self::FAMILIES[$slug]['name'] ?? null;
    }

    /**
     * The @font-face entries of a bundled family, in the shape of TypographyResolverService's `font_faces`
     * (weight, style, url, format) plus `preload`. Empty when a file is missing from the build : never a broken URL.
     *
     * @return list<array{weight: string, style: string, url: string, format: string, preload: bool}>
     */
    public static function faces(string $slug): array
    {
        $faces = [];
        foreach (self::FAMILIES[$slug]['faces'] ?? [] as $face) {
            $url = self::url($face['file']);
            if ($url === null) {
                return [];
            }
            $faces[] = ['weight' => $face['weight'], 'style' => $face['style'], 'url' => $url, 'format' => 'woff2', 'preload' => $face['preload']];
        }

        return $faces;
    }

    private static function url(string $file): ?string
    {
        try {
            if (Vite::isRunningHot() && ! is_file(base_path($file))) {
                return null;
            }
            $url = Vite::asset($file);
        } catch (\Throwable) {
            return null; // not in the build manifest (file absent at build time, or no build)
        }

        return $url !== '' ? $url : null;
    }
}
