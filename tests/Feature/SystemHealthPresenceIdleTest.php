<?php

namespace Tests\Feature;

use App\Core\Automation\SchedulerHeartbeat;
use App\Modules\Platform\Dashboard\SystemHealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Platform › Santé système : presence detection with no activated company is idle, not a warning. */
class SystemHealthPresenceIdleTest extends TestCase
{
    use RefreshDatabase;

    private function presence(): array
    {
        return collect(app(SystemHealthService::class)->check()['sections'])->firstWhere('key', 'presence_detection');
    }

    public function test_no_activated_company_with_a_live_scheduler_is_healthy(): void
    {
        SchedulerHeartbeat::pulse();

        $s = $this->presence();
        $this->assertSame(0, $s['details']['companies_activated']);
        $this->assertSame('healthy', $s['status']);
    }

    public function test_an_activated_company_whose_detector_never_ran_is_still_a_warning(): void
    {
        SchedulerHeartbeat::pulse();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\Market::updateOrCreate(['key' => 'FR'], ['name' => 'FR', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $co = \App\Core\Models\Company::create(['name' => 'Health '.uniqid(), 'slug' => 'health-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        DB::table('workforce_presence_detection_states')->insert(['company_id' => $co->id, 'since' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame('warning', $this->presence()['status']);
    }

    public function test_a_dead_scheduler_is_never_reported_idle(): void
    {
        $this->assertNotSame('healthy', $this->presence()['status'], 'no heartbeat at all : not healthy');
    }
}
