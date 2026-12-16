<?php

namespace Tests\Feature;

use App\Console\Recipe\RecipeDatabaseGuard;
use App\Core\Models\Company;
use App\Core\System\RecipeClock;
use Database\Seeders\DevSeeder;
use Database\Seeders\Recipe\RecipeIsolationProfile;
use Database\Seeders\Recipe\RecipeLogisticsProfile;
use Database\Seeders\Recipe\RecipeP2Profile;
use Database\Seeders\Recipe\RecipePlatformProfile;
use Database\Seeders\RecipeReferenceSeeder;
use Database\Seeders\SystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AllowingRecipeGuard;
use Tests\TestCase;

/**
 * R0 (ChatGPT, 2026-12-16) — the recipe reference seeder can never run on the shared DEV, on PROD or on any base that
 * is not a marked recipe clone : it asks RecipeDatabaseGuard before writing anything.
 */
class R0RecipeReferenceSeederGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_refused_on_an_unmarked_database_before_writing_anything(): void
    {
        $users = \App\Core\Models\User::count();
        try {
            $this->seed(RecipeReferenceSeeder::class);
            $this->fail('the reference seeder ran on an unmarked database');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('RecipeReferenceSeeder refused', $e->getMessage());
        }
        $this->assertSame($users, \App\Core\Models\User::count(), 'nothing written');
    }

    public function test_the_guard_refuses_production_and_known_dev_or_production_databases(): void
    {
        $marked = fn (string $db) => ['connection' => 'mysql', 'driver' => 'mysql', 'configured' => $db, 'actual' => $db, 'markers' => [$db]];
        $this->assertNotSame([], RecipeDatabaseGuard::decide($marked('leezr_recipe_ref'), 'production'), 'APP_ENV production');
        foreach (['leezr', 'c1leezr', 'c1leezrdev'] as $db) {
            $this->assertNotSame([], RecipeDatabaseGuard::decide($marked($db), 'local'), $db);
        }
        $this->assertSame([], RecipeDatabaseGuard::decide($marked('leezr_recipe_ref'), 'local'), 'a marked recipe clone is accepted');
    }

    /** The reference clock runs from its instant (a frozen one never closes a limiter window) ; without « running » it stays frozen. */
    public function test_the_recipe_clock_runs_from_its_instant_when_asked(): void
    {
        $written = 1_800_000_000;
        $this->assertSame('2027-01-20T06:00:00+00:00', RecipeClock::instant("2027-01-20T06:00:00Z\n", $written, $written + 600)->toIso8601String(), 'frozen');
        $this->assertSame('2027-01-20T06:10:00+00:00', RecipeClock::instant("2027-01-20T06:00:00Z\nrunning\n", $written, $written + 600)->toIso8601String(), 'running');
        $this->assertSame('2027-01-20T06:00:00+00:00', RecipeClock::instant("2027-01-20T06:00:00Z\nrunning", $written, $written - 5)->toIso8601String(), 'never before its instant');
    }

    public function test_each_profile_is_refused_alone_on_an_unmarked_database(): void
    {
        foreach ([RecipePlatformProfile::class, RecipeLogisticsProfile::class, RecipeIsolationProfile::class, RecipeP2Profile::class] as $profile) {
            $users = \App\Core\Models\User::count();
            try {
                $this->seed($profile);
                $this->fail("{$profile} ran on an unmarked database");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('RecipeReferenceSeeder refused', $e->getMessage(), $profile);
            }
            $this->assertSame($users, \App\Core\Models\User::count(), "{$profile} : nothing written");
        }
    }

    /** On a marked clone (guard proven) : the reference profiles are built on the local seed, and a second run changes nothing. */
    public function test_builds_the_reference_profiles_idempotently_when_the_guard_proves_a_marked_clone(): void
    {
        $this->app->instance(RecipeDatabaseGuard::class, new AllowingRecipeGuard);
        $this->seed(SystemSeeder::class);
        $this->seed(DevSeeder::class);
        $this->seed(RecipeReferenceSeeder::class);

        $counts = fn () => collect(['users', 'companies', 'memberships', 'company_roles', 'workforce_employees', 'workforce_employment_contracts',
            'document_templates', 'jobdomains', 'jobdomain_roles', 'platform_users', 'workforce_payroll_runs', 'workforce_timesheet_periods'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
        $first = $counts();

        $logistics = Company::where('slug', 'leezr-logistics')->firstOrFail();
        foreach (['manager@leezr.test', 'rh-nopay@leezr.test', 'salarie@leezr.test', 'mf2-sanscontrat@leezr.test', 'mf2-partiel@leezr.test', 'mf2-manager@leezr.test'] as $email) {
            $this->assertTrue($logistics->memberships()->whereHas('user', fn ($q) => $q->where('email', $email))->exists(), $email);
        }
        $this->assertSame(1, Company::where('name', 'Transports Fictifs 59')->count());
        $this->assertTrue(Company::where('slug', 'sec-recette')->exists());
        $this->assertTrue(Company::where('slug', 'beta-services-e2e')->exists());
        foreach (['company_cdi_default', 'recipe_cdi_published', 'recipe_attestation_travail'] as $code) {
            $this->assertTrue(DB::table('document_templates')->where('company_id', $logistics->id)->where('code', $code)->exists(), $code);
        }
        $this->assertTrue(DB::table('document_templates')->whereNull('company_id')->where('code', 'contract_logistique_cariste')->exists());
        $this->assertSame(0, DB::table('jobdomains')->whereNotIn('id', DB::table('jobdomain_roles')->select('jobdomain_id'))->where('key', '!=', 'beta-services')->count(),
            'every trade with roles to propose has its roles');
        $this->assertSame('computed', DB::table('workforce_payroll_runs')->where('company_id', $logistics->id)->value('status'));

        $this->seed(RecipeReferenceSeeder::class);
        $this->assertSame($first, $counts(), 'a second run changes nothing');
    }
}
