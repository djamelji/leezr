<?php

namespace Tests\Feature;

use App\Core\Jobdomains\Jobdomain;
use App\Platform\Models\PlatformPermission;
use App\Platform\Models\PlatformRole;
use App\Platform\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MF-4 — the trade studio's progress (catalogue card and studio overview read the same server computation) : seven
 * steps in the order a trade is built ; a trade without specific populations is « optional » there (universal base) ;
 * what a freshly created trade lacks is said, and declaring its capabilities completes that step. Fictitious trades.
 */
class Mf4JobdomainStudioProgressTest extends TestCase
{
    use RefreshDatabase;

    private function operator(array $perms, string $key): PlatformUser
    {
        $role = PlatformRole::create(['key' => $key, 'name' => ucfirst($key)]);
        $role->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
        $u = PlatformUser::create(['first_name' => $key, 'last_name' => 'Op', 'email' => $key.'@test.com', 'password' => 'P@ssw0rd!Strong']);
        $u->roles()->attach($role->id);

        return $u;
    }

    public function test_a_new_trade_says_what_is_missing_and_its_capabilities_complete_their_step(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $admin = $this->operator(['manage_jobdomains'], 'trade_admin');

        $id = $this->actingAs($admin, 'platform')->postJson('/api/platform/jobdomains', ['key' => 'restauration_fiction', 'label' => 'Restauration (fiction)'])
            ->assertOk()->json('jobdomain.id');

        $p = $this->actingAs($admin, 'platform')->getJson("/api/platform/jobdomains/{$id}/studio")->assertOk()->json();
        $this->assertSame(['identity', 'modules', 'population', 'roles', 'file', 'rules'], array_column($p['steps'], 'key'));
        $this->assertSame(6, $p['total']); // MF-5 : functions, access and contracts are one « Rôles du métier » step
        $steps = collect($p['steps'])->keyBy('key');
        $this->assertSame('todo', $steps['identity']['state']);
        $this->assertSame(['description', 'sector'], $steps['identity']['counts']['missing']);
        $this->assertSame('optional', $steps['population']['state'], 'no specific population : the universal base applies');
        $this->assertSame('todo', $steps['roles']['state'], 'only administrative roles (owner, manager) : no job yet');
        $this->assertSame(2, $steps['roles']['counts']['administrative']);
        $this->assertSame($p['done'], collect($p['steps'])->whereIn('state', ['done', 'optional'])->count());
        $this->assertSame(['identity', 'modules', 'roles'], collect($p['steps'])->where('required', true)->pluck('key')->all());
        $this->assertSame('incomplete', $p['state'], 'prerequisites missing');
        $this->assertFalse($p['commercial']['signup_available'], 'a configured trade is not offered at signup by itself');

        $this->actingAs($admin, 'platform')->putJson("/api/platform/jobdomains/{$id}", ['description' => 'Restaurants et traiteurs', 'sector' => 'Hôtellerie-restauration'])->assertOk();
        // the universal activities sent back by the screen are not stored as the trade's own
        $this->actingAs($admin, 'platform')->putJson("/api/platform/jobdomains/{$id}/capabilities", [
            'act_presets' => [['key' => 'catering_event', 'name' => 'Prestation traiteur', 'unit' => 'prestation']],
            'activities' => [['key' => 'driving', 'label' => 'driving'], ['key' => 'room_service', 'label' => 'Service en salle']],
        ])->assertOk();
        $this->assertSame(['room_service'], array_column(Jobdomain::findOrFail($id)->capabilities['activities'], 'key'));

        $after = collect($this->actingAs($admin, 'platform')->getJson("/api/platform/jobdomains/{$id}/studio")->assertOk()->json('steps'))->keyBy('key');
        $this->assertSame('done', $after['identity']['state']);
        $this->assertSame('done', $after['population']['state']);
        $this->assertSame(1, $after['population']['counts']['acts']);
        $this->assertSame(1, $after['population']['counts']['activities'], 'only the trade\'s own activities count');
    }

    public function test_the_progress_is_read_with_the_trade_reading_right_only(): void
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $jd = Jobdomain::create(['key' => 'commerce_fiction', 'label' => 'Commerce (fiction)', 'is_active' => true]);

        $this->actingAs($this->operator(['view_jobdomains'], 'trade_viewer'), 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/studio")->assertOk();
        $this->actingAs($this->operator(['view_plans'], 'other_viewer'), 'platform')->getJson("/api/platform/jobdomains/{$jd->id}/studio")->assertForbidden();
    }
}
