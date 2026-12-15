<?php

namespace App\Modules\Platform\Settings\Http;

use App\Core\Theme\BrandLogoStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** MF-6 — Platform › Thème : logo for light backgrounds / for dark backgrounds (upload, back to the Leezr wordmark). */
class ThemeLogoController
{
    public function store(Request $request, string $variant): JsonResponse
    {
        abort_unless(in_array($variant, BrandLogoStore::VARIANTS, true), 404);
        // sharp on high-density screens : at least 64 px high (the largest logo is shown 42 px high)
        $request->validate(['logo' => ['required', 'file', 'mimes:png,webp', 'max:1024', 'dimensions:min_height=64,max_width=4000,max_height=2000']]);

        return response()->json(['logos' => BrandLogoStore::put($variant, $request->file('logo'))]);
    }

    public function destroy(string $variant): JsonResponse
    {
        abort_unless(in_array($variant, BrandLogoStore::VARIANTS, true), 404);

        return response()->json(['logos' => BrandLogoStore::remove($variant)]);
    }
}
