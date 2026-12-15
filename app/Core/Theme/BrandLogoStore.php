<?php

namespace App\Core\Theme;

use App\Platform\Models\PlatformSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * MF-6 — the platform's logos, one for light backgrounds and one for dark backgrounds (theme.logos.{light,dark}).
 * Raster only (PNG / WebP) : an SVG served from our origin may carry scripts. A missing variant falls back to the text
 * wordmark (always readable) — the screens never guess a colour for an image they cannot see.
 */
final class BrandLogoStore
{
    public const VARIANTS = ['light', 'dark'];

    public static function put(string $variant, UploadedFile $file): array
    {
        $setting = PlatformSetting::instance();
        $theme = $setting->theme ?? [];
        $previous = $theme['logos'][$variant] ?? null;

        $path = $file->storeAs('branding', "logo-{$variant}-".substr(hash_file('sha256', $file->getRealPath()), 0, 16).'.'.$file->extension(), 'public');
        $theme['logos'] = array_merge($theme['logos'] ?? [], [$variant => $path]);
        $setting->update(['theme' => $theme]);

        if ($previous && $previous !== $path) {
            Storage::disk('public')->delete($previous);
        }

        return self::urls($theme['logos']);
    }

    public static function remove(string $variant): array
    {
        $setting = PlatformSetting::instance();
        $theme = $setting->theme ?? [];
        if ($path = $theme['logos'][$variant] ?? null) {
            Storage::disk('public')->delete($path);
        }
        unset($theme['logos'][$variant]);
        $setting->update(['theme' => $theme]);

        return self::urls($theme['logos'] ?? []);
    }

    /** @return array{light: ?string, dark: ?string} public URLs (null : the text wordmark) */
    public static function urls(mixed $logos): array
    {
        $out = [];
        foreach (self::VARIANTS as $variant) {
            $path = is_array($logos) ? ($logos[$variant] ?? null) : null;
            $out[$variant] = is_string($path) && $path !== '' ? Storage::disk('public')->url($path) : null;
        }

        return $out;
    }
}
