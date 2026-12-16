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

    public function test_the_status_colour_scheme_is_legacy_until_chosen(): void
    {
        $api = fn () => $this->actingAs($this->admin, 'platform');
        $api()->getJson('/api/platform/theme')->assertJsonPath('theme.status_colors', 'legacy');
        $api()->putJson('/api/platform/theme', $this->payload(['status_colors' => 'accessible']))->assertOk()->assertJsonPath('theme.status_colors', 'accessible');
        $api()->putJson('/api/platform/theme', $this->payload(['status_colors' => 'neon']))->assertStatus(422);
        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/public/theme')->assertJsonPath('status_colors', 'accessible');
    }
}
