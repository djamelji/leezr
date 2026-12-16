<?php

namespace App\Modules\Platform\Settings\Http;

use App\Core\Theme\ThemePalettePolicy;
use App\Core\Theme\ThemePayload;
use App\Core\Theme\UIResolverService;
use App\Platform\Models\PlatformSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ThemeController
{
    public function show(): JsonResponse
    {
        return response()->json([
            'theme' => UIResolverService::forPlatform()->toArray(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'theme' => 'required|in:light,dark,system',
            'skin' => 'required|in:default,bordered',
            'primary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'primary_darken_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'layout' => 'required|in:vertical,horizontal',
            'nav_collapsed' => 'required|boolean',
            'semi_dark' => 'required|boolean',
            'navbar_blur' => 'required|boolean',
            'content_width' => 'required|in:boxed,fluid',
            // MF-6 : optional per-mode overrides of the generated palettes (null / absent token = generated)
            'palettes' => 'sometimes|nullable|array:light,dark',
            'palettes.*' => 'nullable|array:'.implode(',', ThemePayload::PALETTE_TOKENS),
            'palettes.*.*' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ]);
        $validated['palettes'] = ThemePayload::cleanPalettes($validated['palettes'] ?? []);

        // RELEASE-FIX-01 B : a platform's own status colour must read as text (4.5 : 1) — no silent regression
        $violations = ThemePalettePolicy::statusViolations($validated['palettes']);
        if ($violations) {
            return response()->json([
                'message' => __('platformTheme.statusContrast'),
                'errors' => collect($violations)->mapWithKeys(fn ($ratio, $path) => ["palettes.{$path}" => [__('platformTheme.statusContrastItem', ['ratio' => number_format($ratio, 2, ',', ''), 'min' => '4,5'])]])->all(),
            ], 422);
        }

        // R2.1 : the secondary text, the text on the inset and the brand on its tint must still read with the overrides
        $derived = ThemePalettePolicy::derivedViolations($validated['primary_color'], $validated['palettes']);
        if ($derived) {
            return response()->json([
                'message' => __('platformTheme.derivedContrast'),
                'errors' => collect($derived)->mapWithKeys(fn ($ratio, $path) => ["palettes.{$path}" => [__('platformTheme.derivedContrastItem', ['ratio' => number_format($ratio, 2, ',', ''), 'min' => '4,5'])]])->all(),
            ], 422);
        }

        // Explicit boolean cast (never trust request casting)
        $validated['nav_collapsed'] = (bool) $validated['nav_collapsed'];
        $validated['semi_dark'] = (bool) $validated['semi_dark'];
        $validated['navbar_blur'] = (bool) $validated['navbar_blur'];

        // Defensive guard: horizontal layout → force nav_collapsed=false, semi_dark=false
        if ($validated['layout'] === 'horizontal') {
            $validated['nav_collapsed'] = false;
            $validated['semi_dark'] = false;
        }

        // Transaction: read singleton + update
        $theme = DB::transaction(function () use ($validated) {
            $setting = PlatformSetting::instance();
            // RELEASE-FIX-01 : the logo is the typographic wordmark only — a save no longer carries uploaded logos
            $setting->update(['theme' => $validated]);

            return $setting->fresh()->theme;
        });

        return response()->json([
            'theme' => UIResolverService::forPlatform()->toArray(),
            'message' => 'Theme settings updated.',
        ]);
    }
}
