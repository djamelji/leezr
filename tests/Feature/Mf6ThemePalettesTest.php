<?php

namespace Tests\Feature;

use App\Core\Modules\ModuleRegistry;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MF-6 — light and dark palettes governed by Platform › Paramètres › Thème : only the overrides chosen per mode are
 * stored (the rest is generated from the brand colour), delivered to the screens (public theme, /me) ; invalid values
 * are refused ; the existing brand configuration is kept.
 */
class Mf6ThemePalettesTest extends TestCase
{
    use RefreshDatabase;

    private PlatformUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        $this->admin = PlatformUser::create(['first_name' => 'Theme', 'last_name' => 'Admin', 'email' => 'theme-admin@test.com', 'password' => 'P@ssw0rd!Strong']);
        $this->admin->roles()->attach(PlatformRole::where('key', 'super_admin')->first());
    }

    private function payload(array $extra = []): array
    {
        return ['theme' => 'system', 'skin' => 'default', 'primary_color' => '#7367F0', 'primary_darken_color' => '#675DD8',
            'layout' => 'vertical', 'nav_collapsed' => false, 'semi_dark' => false, 'navbar_blur' => true, 'content_width' => 'boxed'] + $extra;
    }

    public function test_per_mode_overrides_are_stored_and_delivered_to_public_screens(): void
    {
        $this->actingAs($this->admin, 'platform')->putJson('/api/platform/theme', $this->payload([
            'palettes' => ['light' => ['contrast' => '#101020'], 'dark' => ['primary' => '#c8c2ff', 'surface' => null]],
        ]))->assertOk()
            ->assertJsonPath('theme.palettes.light.contrast', '#101020')
            ->assertJsonPath('theme.palettes.dark.primary', '#C8C2FF')
            ->assertJsonMissingPath('theme.palettes.dark.surface');

        $this->actingAs($this->admin, 'platform')->getJson('/api/platform/theme')->assertOk()
            ->assertJsonPath('theme.primary_color', '#7367F0')
            ->assertJsonPath('theme.palettes.dark.primary', '#C8C2FF');

        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/public/theme')->assertOk()
            ->assertJsonPath('primary_color', '#7367F0')
            ->assertJsonPath('palettes.light.contrast', '#101020');
    }

    public function test_invalid_tokens_or_colours_are_refused(): void
    {
        $this->actingAs($this->admin, 'platform')->putJson('/api/platform/theme', $this->payload(['palettes' => ['dark' => ['primary' => 'red']]]))
            ->assertStatus(422);
        $this->actingAs($this->admin, 'platform')->putJson('/api/platform/theme', $this->payload(['palettes' => ['dark' => ['shadow' => '#000000']]]))
            ->assertStatus(422);
        $this->actingAs($this->admin, 'platform')->putJson('/api/platform/theme', $this->payload(['palettes' => ['sepia' => []]]))
            ->assertStatus(422);
    }

    public function test_a_save_without_palettes_keeps_the_brand_and_generates_everything(): void
    {
        $this->actingAs($this->admin, 'platform')->putJson('/api/platform/theme', $this->payload())->assertOk()
            ->assertJsonPath('theme.primary_color', '#7367F0');
        $this->actingAs($this->admin, 'platform')->getJson('/api/platform/theme')->assertOk()
            ->assertJsonPath('theme.palettes', []);
    }

    // ─── RELEASE-FIX-01 : the logo is the typographic wordmark only (owner directive) ─────

    public function test_no_logo_can_be_uploaded_and_no_payload_carries_one(): void
    {
        $api = fn () => $this->actingAs($this->admin, 'platform');
        $png = fn () => ['logo' => \Illuminate\Http\UploadedFile::fake()->image('logo.png', 400, 96)];

        // the upload endpoints are gone
        $api()->post('/api/platform/theme/logos/light', $png(), ['Accept' => 'application/json'])->assertNotFound();
        $api()->deleteJson('/api/platform/theme/logos/dark')->assertNotFound();

        // a logo left by the withdrawn feature is neither served nor kept by the next save
        $setting = \App\Platform\Models\PlatformSetting::instance();
        $setting->update(['theme' => ($setting->theme ?? []) + ['logos' => ['light' => 'branding/logo-light-old.png']]]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/public/theme')->assertOk()->assertJsonMissingPath('logos');
        $api()->getJson('/api/platform/theme')->assertOk()->assertJsonMissingPath('theme.logos');
        $api()->putJson('/api/platform/theme', $this->payload())->assertOk()->assertJsonMissingPath('theme.logos');
        $this->assertArrayNotHasKey('logos', \App\Platform\Models\PlatformSetting::instance()->theme);
    }

    public function test_status_colours_are_accessible_for_everyone_and_a_custom_one_must_read(): void
    {
        $api = fn () => $this->actingAs($this->admin, 'platform');

        // the transitional legacy/accessible switch is gone : nothing carries it, a stored one is dropped by the next save
        $setting = \App\Platform\Models\PlatformSetting::instance();
        $setting->update(['theme' => ($setting->theme ?? []) + ['status_colors' => 'legacy']]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/public/theme')->assertOk()->assertJsonMissingPath('status_colors');
        $api()->getJson('/api/platform/theme')->assertOk()->assertJsonMissingPath('theme.status_colors');
        $api()->putJson('/api/platform/theme', $this->payload(['status_colors' => 'legacy']))->assertOk()->assertJsonMissingPath('theme.status_colors');
        $this->assertArrayNotHasKey('status_colors', \App\Platform\Models\PlatformSetting::instance()->theme);

        // a custom status colour that does not read as text (the shipped light warning, 2.04 : 1 on white) is refused
        $api()->putJson('/api/platform/theme', $this->payload(['palettes' => ['light' => ['warning' => '#FF9F43']]]))
            ->assertStatus(422)->assertJsonValidationErrors(['palettes.light.warning']);
        // also against a custom panel : a dark surface makes a deep green unreadable
        $api()->putJson('/api/platform/theme', $this->payload(['palettes' => ['dark' => ['success' => '#177340']]]))
            ->assertStatus(422)->assertJsonValidationErrors(['palettes.dark.success']);
        // the primary is the main button, the links and the focus ring : an unreadable override is refused too…
        $api()->putJson('/api/platform/theme', $this->payload(['palettes' => ['light' => ['primary' => '#FFC107']]]))
            ->assertStatus(422)->assertJsonValidationErrors(['palettes.light.primary']);
        // …while the brand colour itself is never refused (the palette uses its nearest readable nuance)
        $api()->putJson('/api/platform/theme', $this->payload(['primary_color' => '#FFC107']))->assertOk();
        // a readable one is kept
        $api()->putJson('/api/platform/theme', $this->payload(['palettes' => ['light' => ['warning' => '#8F5926']]]))
            ->assertOk()->assertJsonPath('theme.palettes.light.warning', '#8F5926');
    }

    public function test_the_php_policy_mirrors_the_generated_palette(): void
    {
        // the generated colours (palette.js) pass the server rule ; the shipped legacy ones do not
        foreach (['#177340', '#00707D', '#8F5926', '#B8373A'] as $hex) {
            $this->assertSame([], \App\Core\Theme\ThemePalettePolicy::statusViolations(['light' => ['success' => $hex]]), $hex);
        }
        foreach (['#42CE80', '#33C8DA', '#FF9F43', '#FF9B9E'] as $hex) {
            $this->assertSame([], \App\Core\Theme\ThemePalettePolicy::statusViolations(['dark' => ['info' => $hex]]), $hex);
        }
        $this->assertLessThan(2.1, \App\Core\Theme\ThemePalettePolicy::statusViolations(['light' => ['warning' => '#FF9F43']])['light.warning']);
    }

    public function test_r21_overrides_that_break_the_derived_checks_are_refused_on_save(): void
    {
        $this->actingAs($this->admin, 'platform')->putJson('/api/platform/theme', $this->payload([
            'palettes' => ['light' => ['text' => '#8A8A8A']],
        ]))->assertStatus(422)->assertJsonValidationErrors(['palettes.light.text-inset']);

        $this->actingAs($this->admin, 'platform')->putJson('/api/platform/theme', $this->payload([
            'palettes' => ['light' => ['surface' => '#FAFAF7', 'text' => '#222222']],
        ]))->assertOk();
        // the fixture's refusals reach the API : a mid-grey contrasted panel (white 4.48 : 1) and a text just under 4.5
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/theme-derived-tokens.json')), true);
        foreach ($fixture['cases'] as $c) {
            if (! $c['overrides']) {
                continue;
            }
            $response = $this->actingAs($this->admin, 'platform')->putJson('/api/platform/theme', array_merge($this->payload(), [
                'primary_color' => $c['brand'],
                'palettes' => [$c['mode'] => $c['overrides']],
            ]));
            if ($c['refused']) {
                $response->assertStatus(422)->assertJsonValidationErrors(array_map(fn ($k) => "palettes.{$k}", $c['refused']));
            } else {
                $response->assertOk();
            }
        }
    }
}
