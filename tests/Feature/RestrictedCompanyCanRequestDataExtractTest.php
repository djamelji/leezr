<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermissionCatalog;
use App\Core\Billing\Subscription;
use App\Core\DataExtract\ExtractCapacity;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\DownloadsCompanyExports;
use Tests\TestCase;

/**
 * ADR-845 + release B3 — a company whose business access is restricted (payment pending, subscription over) keeps the
 * right to get its data back : the extraction request (moved from /data-exports to /data-extracts) stays allowed,
 * while ordinary business writes stay refused.
 */
class RestrictedCompanyCanRequestDataExtractTest extends TestCase
{
    use DownloadsCompanyExports, RefreshDatabase;

    private string $lockPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        CompanyPermissionCatalog::sync();
        Storage::fake('local');
        Notification::fake();
        $this->lockPath = sys_get_temp_dir().'/leezr-test-lock-'.Str::random(10).'/generation.lock';
        config(['company_lifecycle.export.machine_lock' => $this->lockPath, 'queue.default' => 'database']);
        ExtractCapacity::$freeSpace = fn () => (float) PHP_INT_MAX;
    }

    protected function tearDown(): void
    {
        ExtractCapacity::$freeSpace = null;
        @unlink($this->lockPath);
        @rmdir(dirname($this->lockPath));
        parent::tearDown();
    }

    public function test_a_restricted_company_owner_can_still_request_the_data_extract(): void
    {
        $company = Company::create(['name' => 'Restreinte', 'slug' => 'restreinte-'.uniqid(), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $owner = User::factory()->create();
        $company->memberships()->create(['user_id' => $owner->id, 'role' => 'owner']);
        Subscription::create(['company_id' => $company->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'pending_payment',
            'provider' => 'internal', 'is_current' => 1, 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $this->assertFalse($company->fresh()->hasBusinessAccess(), 'the company is restricted');

        // an ordinary business write is refused …
        $this->downloader($owner, $company->id)->postJson('/api/company/members', ['email' => 'x@y.test', 'first_name' => 'X', 'last_name' => 'Y'])
            ->assertStatus(402)->assertJsonPath('code', 'subscription_required');

        // … getting one's data back is not
        $this->downloader($owner, $company->id)->postJson('/api/company/data-extracts')->assertStatus(202);
    }
}
