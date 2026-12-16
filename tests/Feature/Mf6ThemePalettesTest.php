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

    // ─── logos for light / dark backgrounds ─────

    public function test_logos_per_background_are_uploaded_kept_by_a_theme_save_and_removable(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $api = fn () => $this->actingAs($this->admin, 'platform');

        $light = $api()->post('/api/platform/theme/logos/light', ['logo' => \Illuminate\Http\UploadedFile::fake()->image('logo.png', 400, 96)], ['Accept' => 'application/json'])
            ->assertOk()->json('logos');
        $this->assertNotNull($light['light']);
        $this->assertNull($light['dark']);

        // a theme save (colours) keeps the logos
        $api()->putJson('/api/platform/theme', $this->payload())->assertOk()->assertJsonPath('theme.logos.light', $light['light']);
        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/public/theme')->assertOk()->assertJsonPath('logos.light', $light['light'])->assertJsonPath('logos.dark', null);

        // replaced : the previous file goes
        $old = \App\Platform\Models\PlatformSetting::instance()->theme['logos']['light'];
        $api()->post('/api/platform/theme/logos/light', ['logo' => \Illuminate\Http\UploadedFile::fake()->image('other.webp', 300, 80)], ['Accept' => 'application/json'])->assertOk();
        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing($old);

        $api()->deleteJson('/api/platform/theme/logos/light')->assertOk()->assertJsonPath('logos.light', null);
    }

    public function test_a_logo_must_be_a_sharp_raster_image(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $api = fn () => $this->actingAs($this->admin, 'platform');
        $post = fn ($file, $variant = 'dark') => $api()->post("/api/platform/theme/logos/$variant", ['logo' => $file], ['Accept' => 'application/json']);

        $post(\Illuminate\Http\UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'))->assertStatus(422);
        $post(\Illuminate\Http\UploadedFile::fake()->image('tiny.png', 120, 32))->assertStatus(422);
        $post(\Illuminate\Http\UploadedFile::fake()->image('logo.png', 400, 96), 'sepia')->assertStatus(404);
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

    public function test_only_a_theme_manager_can_change_the_logos(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $viewer = PlatformUser::create(['first_name' => 'No', 'last_name' => 'Theme', 'email' => 'no-theme@test.com', 'password' => 'P@ssw0rd!Strong']);
        $role = PlatformRole::create(['key' => 'r'.uniqid(), 'name' => 'Modules only']);
        $role->permissions()->sync(\App\Platform\Models\PlatformPermission::whereIn('key', ['view_modules'])->pluck('id')->all());
        $viewer->roles()->attach($role);

        $file = fn () => ['logo' => \Illuminate\Http\UploadedFile::fake()->image('logo.png', 400, 96)];
        $this->actingAs($viewer, 'platform')->post('/api/platform/theme/logos/light', $file(), ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($viewer, 'platform')->deleteJson('/api/platform/theme/logos/light')->assertForbidden();
        $this->assertNull(\App\Platform\Models\PlatformSetting::instance()->theme['logos']['light'] ?? null);
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('public')->allFiles('branding'));

        // nobody signed in : refused too
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->post('/api/platform/theme/logos/light', $file(), ['Accept' => 'application/json'])->assertUnauthorized();
    }
}
