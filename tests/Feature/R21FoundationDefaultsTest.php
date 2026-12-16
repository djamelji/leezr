<?php

namespace Tests\Feature;

use App\Core\Theme\ThemePalettePolicy;
use App\Core\Theme\UIResolverService;
use App\Core\Typography\BundledFontFamilies;
use App\Core\Typography\TypographyResolverService;
use App\Platform\Models\PlatformFont;
use App\Platform\Models\PlatformFontFamily;
use App\Platform\Models\PlatformSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * R2.1 LEEZR ONE — graphic foundation : the recommended defaults (opaque top bar, full width, Inter as the interface
 * font) apply ONLY where the platform has saved nothing ; a saved choice is never overwritten.
 */
class R21FoundationDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private function fakeBuild(bool $built = true): void
    {
        Vite::shouldReceive('isRunningHot')->andReturn(false);
        $built
            ? Vite::shouldReceive('asset')->andReturnUsing(fn (string $f) => '/build/assets/'.basename($f, '.woff2').'-hash.woff2')
            : Vite::shouldReceive('asset')->andThrow(new \Exception('Unable to locate file in Vite manifest'));
    }

    // ─── Theme : defaults only where nothing is saved ─────────────────────────────

    public function test_with_nothing_saved_the_top_bar_is_opaque_and_the_content_fluid(): void
    {
        PlatformSetting::instance()->update(['theme' => null]);

        $theme = UIResolverService::forPlatform();

        $this->assertFalse($theme->navbarBlur);
        $this->assertSame('fluid', $theme->contentWidth);
        $this->assertSame('vertical', $theme->layout);
        $this->assertFalse($theme->semiDark);
    }

    public function test_saved_blur_and_boxed_width_are_kept(): void
    {
        PlatformSetting::instance()->update(['theme' => [
            'theme' => 'light', 'skin' => 'bordered', 'primary_color' => '#0E7C66', 'primary_darken_color' => '#0B6654',
            'layout' => 'horizontal', 'nav_collapsed' => true, 'semi_dark' => true, 'navbar_blur' => true, 'content_width' => 'boxed',
        ]]);

        $theme = UIResolverService::forPlatform()->toArray();

        $this->assertTrue($theme['navbar_blur']);
        $this->assertSame('boxed', $theme['content_width']);
        $this->assertSame(['light', 'bordered', '#0E7C66', 'horizontal', true, true],
            [$theme['theme'], $theme['skin'], $theme['primary_color'], $theme['layout'], $theme['nav_collapsed'], $theme['semi_dark']]);
    }

    public function test_a_partly_saved_theme_takes_the_new_defaults_only_for_the_missing_keys(): void
    {
        PlatformSetting::instance()->update(['theme' => ['primary_color' => '#0E7C66', 'navbar_blur' => true]]);

        $theme = UIResolverService::forPlatform();

        $this->assertTrue($theme->navbarBlur, 'saved : kept');
        $this->assertSame('fluid', $theme->contentWidth, 'not saved : the new default');
        $this->assertSame('#0E7C66', $theme->primaryColor);
    }

    public function test_the_php_policy_uses_the_leezr_one_canvas_and_the_generated_status_colours_still_pass(): void
    {
        $base = (new \ReflectionClassConstant(ThemePalettePolicy::class, 'BASE'))->getValue();
        $this->assertSame('#F3F2F7', $base['light']['background']);

        foreach (['#177340', '#00707D', '#8F5926', '#B8373A'] as $hex) {
            $this->assertSame([], ThemePalettePolicy::statusViolations(['light' => ['success' => $hex]]), $hex);
        }
        // a background override is the platform's choice : the policy measures against it
        $this->assertSame([], ThemePalettePolicy::statusViolations(['light' => ['background' => '#F8F7FA', 'warning' => '#8F5926']]));
    }

    // ─── Typography : Inter by default, never over a saved choice ────────────────

    public function test_with_no_family_chosen_the_interface_font_is_the_bundled_inter(): void
    {
        $this->fakeBuild();
        PlatformSetting::instance()->update(['typography' => null]);

        $t = TypographyResolverService::forPlatform();

        $this->assertSame('local', $t['active_source']);
        $this->assertSame('Inter', $t['active_family_name']);
        $this->assertSame([['100 900', 'normal', true], ['100 900', 'italic', false]],
            array_map(fn ($f) => [$f['weight'], $f['style'], $f['preload']], $t['font_faces']));
        $this->assertStringStartsWith('/build/assets/InterVariable', $t['font_faces'][0]['url']);
        $this->assertSame('woff2', $t['font_faces'][0]['format']);
    }

    public function test_a_saved_google_family_is_kept(): void
    {
        $this->fakeBuild();
        PlatformSetting::instance()->update(['typography' => [
            'active_source' => 'google', 'active_family_id' => null, 'google_fonts_enabled' => true,
            'google_active_family' => 'Poppins', 'google_weights' => [400, 600],
        ]]);

        $t = TypographyResolverService::forPlatform();

        $this->assertSame('google', $t['active_source']);
        $this->assertSame('Poppins', $t['active_family_name']);
        $this->assertSame([], $t['font_faces']);
    }

    public function test_a_saved_google_family_reaches_the_first_paint_of_the_page(): void
    {
        // the Public Sans loader plugin is gone : the saved Google family must still be delivered to the page, whose
        // early init (application.blade.php) injects the Google <link> — tests/js/typography-google-saved.test.mjs
        $this->withoutVite();
        PlatformSetting::instance()->update(['typography' => [
            'active_source' => 'google', 'active_family_id' => null, 'google_fonts_enabled' => true,
            'google_active_family' => 'Poppins', 'google_weights' => [400, 600],
        ]]);

        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('"active_source":"google"', $html);
        $this->assertStringContainsString('"active_family_name":"Poppins"', $html);
        $this->assertStringContainsString("link.href = 'https://fonts.googleapis.com/css2?family='", $html);
        $this->assertStringNotContainsString('as="font" type="font/woff2"', $html, 'no local preload for a Google family');
    }

    public function test_a_saved_uploaded_family_is_kept(): void
    {
        $this->fakeBuild();
        $family = PlatformFontFamily::create(['name' => 'Brand Sans', 'slug' => 'brand-sans', 'source' => 'local', 'is_enabled' => true]);
        PlatformFont::create(['family_id' => $family->id, 'weight' => 400, 'style' => 'normal', 'format' => 'woff2', 'file_path' => 'fonts/brand-sans/r.woff2', 'original_name' => 'r.woff2', 'sha256' => str_repeat('a', 64)]);
        PlatformSetting::instance()->update(['typography' => ['active_source' => 'local', 'active_family_id' => $family->id, 'google_fonts_enabled' => false]]);

        $t = TypographyResolverService::forPlatform();

        $this->assertSame('Brand Sans', $t['active_family_name']);
        $this->assertCount(1, $t['font_faces']);
        $this->assertSame(400, $t['font_faces'][0]['weight']);
    }

    public function test_inter_can_be_chosen_explicitly_from_the_seeded_family(): void
    {
        $this->fakeBuild();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $inter = PlatformFontFamily::where('slug', BundledFontFamilies::DEFAULT_SLUG)->firstOrFail();
        $this->assertSame(['Inter', 'local'], [$inter->name, $inter->source]);
        PlatformSetting::instance()->update(['typography' => ['active_source' => 'local', 'active_family_id' => $inter->id, 'google_fonts_enabled' => false]]);

        $t = TypographyResolverService::forPlatform();

        $this->assertSame('Inter', $t['active_family_name']);
        $this->assertCount(2, $t['font_faces']);
    }

    public function test_without_the_built_font_files_the_interface_keeps_its_fallback_stack(): void
    {
        $this->fakeBuild(false);
        PlatformSetting::instance()->update(['typography' => null]);

        $t = TypographyResolverService::forPlatform();

        $this->assertNull($t['active_family_name']);
        $this->assertSame([], $t['font_faces']);
    }

    public function test_a_new_platform_starts_with_inter_and_the_seeder_never_overwrites_a_saved_typography(): void
    {
        $this->fakeBuild();
        PlatformSetting::query()->delete();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $this->assertSame('local', PlatformSetting::instance()->typography['active_source']);
        $this->assertNull(PlatformSetting::instance()->typography['active_family_id']);
        $this->assertSame('Inter', TypographyResolverService::forPlatform()['active_family_name']);

        $saved = ['active_source' => 'google', 'active_family_id' => null, 'google_fonts_enabled' => true, 'google_active_family' => 'Poppins', 'google_weights' => [400]];
        PlatformSetting::instance()->update(['typography' => $saved, 'theme' => ['navbar_blur' => true, 'content_width' => 'boxed']]);
        $this->seed(\Database\Seeders\PlatformSeeder::class);

        $this->assertSame($saved, PlatformSetting::instance()->fresh()->typography);
        $this->assertSame(['navbar_blur' => true, 'content_width' => 'boxed'], PlatformSetting::instance()->fresh()->theme);
        $this->assertSame('Poppins', TypographyResolverService::forPlatform()['active_family_name']);
    }

    public function test_the_page_preloads_the_bundled_interface_font(): void
    {
        $this->withoutVite();
        Vite::shouldReceive('isRunningHot')->andReturn(false);
        Vite::shouldReceive('asset')->andReturnUsing(fn (string $f) => '/build/assets/'.basename($f, '.woff2').'-hash.woff2');
        Vite::shouldReceive('__invoke')->andReturn('');
        Vite::shouldReceive('useCspNonce', 'cspNonce', 'preloadedAssets')->andReturn(null);
        PlatformSetting::instance()->update(['typography' => null]);

        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('<link rel="preload" href="/build/assets/InterVariable-hash.woff2" as="font" type="font/woff2" crossorigin />', $html);
        $this->assertStringNotContainsString('InterVariable-Italic-hash.woff2" as="font"', $html, 'the italic is loaded on demand only');
        $this->assertStringNotContainsString('fonts.googleapis.com/css2?family=Inter', $html);
    }

    public function test_php_derived_tokens_and_checks_equal_the_js_fixture(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/theme-derived-tokens.json')), true);
        $this->assertGreaterThanOrEqual(6, count($fixture['cases']));
        $modes = [];
        $refused = [];
        foreach ($fixture['cases'] as $c) {
            $label = "{$c['case']} {$c['mode']}";
            $this->assertSame($c['tokens'], ThemePalettePolicy::derivedTokens($c['mode'], $c['brand'], $c['overrides']), $label);
            $checks = array_map('floatval', $c['checks']);
            $this->assertSame($checks, ThemePalettePolicy::derivedChecks($c['mode'], $c['brand'], $c['overrides']), $label);
            // the same refusals as the JS settings screen (empty overrides = never refused)
            $this->assertSame($c['refused'], array_keys(ThemePalettePolicy::derivedViolations($c['brand'], [$c['mode'] => $c['overrides']])), $label);
            $modes[$c['case']][] = $c['mode'];
            $refused[] = $c['refused'];
        }
        // the default brand and at least two override sets, both modes each
        $this->assertSame(['light', 'dark'], $modes['default brand']);
        $this->assertSame(['light', 'dark'], $modes['override set A']);
        $this->assertSame(['light', 'dark'], $modes['override set B']);
        // the fixture carries refusals (incl. the contrasted panel) and a pair either side of the 4.5 threshold
        $refused = array_merge(...$refused);
        $this->assertContains('light.text-inset', $refused);
        $this->assertContains('dark.on-contrast', $refused);
        $this->assertCount(2, array_filter($fixture['cases'], fn ($c) => str_starts_with($c['case'], 'threshold') && $c['mode'] === 'light'));
    }

    public function test_derived_checks_are_only_enforced_where_overrides_can_break_them(): void
    {
        $this->assertSame([], ThemePalettePolicy::derivedViolations('#5D50E6', []));
        $this->assertSame([], ThemePalettePolicy::derivedViolations('#FFC107', []));
        $this->assertSame([], ThemePalettePolicy::derivedViolations('#5D50E6', ['light' => ['surface' => '#FAFAF7', 'text' => '#222222']]));

        // a pale text override : the text no longer reads on the inset
        $v = ThemePalettePolicy::derivedViolations('#5D50E6', ['light' => ['text' => '#8A8A8A']]);
        $this->assertArrayHasKey('light.text-inset', $v);
        $this->assertLessThan(4.5, $v['light.text-inset']);
        // a dark canvas override under a light panel : the muted text (tuned for the panel) fails on the canvas
        $v = ThemePalettePolicy::derivedViolations('#5D50E6', ['dark' => ['background' => '#9A98B0']]);
        $this->assertArrayHasKey('dark.muted-background', $v);
    }
}
