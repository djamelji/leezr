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
}
