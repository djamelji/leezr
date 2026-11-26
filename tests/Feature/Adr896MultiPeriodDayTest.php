<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Workforce\DayDeclaration;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\TimeEntry;
use App\Core\Workforce\TimeEntryPosition;
use App\Core\Workforce\TimePolicy;
use App\Core\Workforce\WorkLocation;
use App\Modules\Workforce\Time\Policies\TimePolicyResolver;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ActivatesCompanyModules;
use Tests\Support\SetsUpCompanyRbac;
use Tests\TestCase;

/**
 * ADR-896 (Lot 5.1) — several work periods a day : a new period once the previous one is closed, never two open nor
 * overlapping (clock-in, correction, manual entry), interruptions between periods are not breaks, day totals sum the
 * closed periods, a night period across midnight stays the current period, DST nights measured on instants, mode B/C
 * offer no new period, tenant isolation.
 *
 * Fixture copied from ADR-870 : — time-tracking policies: inheritance employee > position > Company > built-in,
 * Market floors (mode C substitute, days counting only on forfait_jours), enforcement in the single clock engine,
 * proportionate geolocation (off stores nothing, conditional accepts a refusal, required refuses), site QR proof,
 * mode B declarations validated through the inbox, coordinates behind a dedicated right with an access log, purge.
 */
class Adr896MultiPeriodDayTest extends TestCase
{
    use RefreshDatabase, SetsUpCompanyRbac, ActivatesCompanyModules;

    private Company $c;
    private User $owner;
    private User $karimU;
    private User $leaU;
    private Employee $karim;
    private Employee $lea;
    private JobRole $driver;
    private JobRole $ops;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        $this->seed(\Database\Seeders\MarketRuleSetSeeder::class);
        $this->seed(\Database\Seeders\NotificationTopicSeeder::class); // ADR-895 : decision notifications
        Notification::fake();
        Carbon::setTestNow('2026-09-28 08:00:00');
        $this->c = $this->company('a');
        $this->owner = $this->member($this->c, 'owner');
        $this->karimU = $this->member($this->c, 'user', []);
        $this->leaU = $this->member($this->c, 'user', []);
        $this->actingAs($this->owner);
        $this->driver = JobRole::create(['company_id' => $this->c->id, 'title' => 'Chauffeur-livreur']);
        $this->ops = JobRole::create(['company_id' => $this->c->id, 'title' => "Responsable d'exploitation"]);
        $this->karim = $this->employee('Karim', $this->karimU, $this->driver, 'horaire');
        $this->lea = $this->employee('Léa', $this->leaU, $this->driver, 'horaire');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function company(string $tag): Company
    {
        \App\Core\Markets\Market::firstOrCreate(['key' => 'FR'], ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce']]);
        $c = Company::create(['name' => strtoupper($tag), 'slug' => 'tp-'.$tag.'-'.uniqid(), 'jobdomain_key' => 'logistique', 'plan_key' => 'business', 'market_key' => 'FR']);
        $this->activateCompanyModules($c);
        \App\Core\Modules\CompanyModuleActivationReason::firstOrCreate(['company_id' => $c->id, 'module_key' => 'workforce'], ['reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        $this->setUpCompanyRbac($c);

        return $c;
    }

    private function member(Company $c, string $base, ?array $perms = null): User
    {
        $roleId = null;
        if ($base !== 'owner') {
            $role = CompanyRole::create(['company_id' => $c->id, 'key' => 'r'.uniqid(), 'name' => 'R']);
            $role->syncPermissionsSafe(CompanyPermission::whereIn('key', $perms ?? [])->pluck('id')->all());
            $roleId = $role->id;
        }
        $u = User::factory()->create();
        $c->memberships()->create(['user_id' => $u->id, 'role' => $base, 'company_role_id' => $roleId]);

        return $u;
    }

    private function employee(string $name, User $u, JobRole $role, string $model): Employee
    {
        $e = Employee::create(['company_id' => $this->c->id, 'user_id' => $u->id, 'job_role_id' => $role->id, 'first_name' => $name, 'last_name' => 'T', 'email' => uniqid().'@co.test', 'status' => 'active', 'hire_date' => '2026-01-01']);
        $contract = app(CreateContractUseCase::class)->execute(employee: $e, contractType: 'cdi', workModelKey: $model, startDate: '2026-01-01', weeklyHours: 35.0);
        app(ActivateContractUseCase::class)->execute($contract);

        return $e;
    }

    private function as(User $u)
    {
        return $this->actingAs($u)->withHeaders(['X-Company-Id' => $this->c->id]);
    }


    private function at(string $local): void
    {
        Carbon::setTestNow(Carbon::parse($local, 'Europe/Paris')->utc());
    }

    private function me(User $u): array
    {
        return $this->as($u)->getJson('/api/workforce/me')->assertOk()->json();
    }

    public function test_two_periods_with_a_break_and_an_interruption_make_one_day(): void
    {
        $this->at('2026-09-28 08:00');
        $first = $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'web'])->assertCreated()->json('id');
        $this->at('2026-09-28 10:00');
        $this->as($this->karimU)->postJson('/api/workforce/me/break/start', ['channel' => 'web'])->assertSuccessful();
        $this->at('2026-09-28 10:15');
        $this->as($this->karimU)->postJson('/api/workforce/me/break/end', ['channel' => 'web'])->assertSuccessful();
        $this->at('2026-09-28 12:00');
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-out', ['channel' => 'web'])->assertSuccessful();

        $me = $this->me($this->karimU);
        $this->assertTrue($me['day']['can_start_period']);
        $this->assertSame(225, $me['day']['closed_worked_minutes']);

        // a second clock-in while the first is open is impossible ; after it is closed, a NEW period (the first kept)
        $this->at('2026-09-28 13:30');
        $second = $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'web'])->assertCreated()->json('id');
        $this->assertNotSame($first, $second);
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'web'])->assertStatus(422);
        $this->assertFalse($this->me($this->karimU)['day']['can_start_period']);
        $this->at('2026-09-28 17:00');
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-out', ['channel' => 'web'])->assertSuccessful();

        $day = $this->me($this->karimU)['day'];
        $this->assertCount(2, $day['periods']);
        $this->assertSame(225 + 210, $day['closed_worked_minutes']);
        $this->assertSame(15, $day['closed_break_minutes']);       // the break inside period 1 only
        $this->assertSame(90, $day['interruption_minutes']);       // 12:00 → 13:30, never a break, never work
        $this->assertSame(1, $day['periods'][0]['number']);
        $this->assertSame(225, TimeEntry::find($first)->total_worked_minutes); // the first period is untouched
        $this->assertSame(2, TimeEntry::where('employee_id', $this->karim->id)->whereDate('date', '2026-09-28')->count());
    }

    public function test_corrections_and_manual_periods_never_overlap(): void
    {
        $this->at('2026-09-28 18:00');
        $a = TimeEntry::create(['company_id' => $this->c->id, 'employee_id' => $this->karim->id, 'date' => '2026-09-28', 'clock_in' => Carbon::parse('2026-09-28 08:00', 'Europe/Paris')->utc(), 'clock_out' => Carbon::parse('2026-09-28 12:00', 'Europe/Paris')->utc(), 'status' => 'completed', 'source' => 'manual', 'total_worked_minutes' => 240, 'total_break_minutes' => 0]);
        $b = TimeEntry::create(['company_id' => $this->c->id, 'employee_id' => $this->karim->id, 'date' => '2026-09-28', 'clock_in' => Carbon::parse('2026-09-28 13:00', 'Europe/Paris')->utc(), 'clock_out' => Carbon::parse('2026-09-28 17:00', 'Europe/Paris')->utc(), 'status' => 'completed', 'source' => 'manual', 'total_worked_minutes' => 240, 'total_break_minutes' => 0]);

        // a correction that runs into the afternoon period is refused, with the conflicting period named
        $r = $this->as($this->owner)->putJson("/api/workforce/time-entries/{$a->id}", ['clock_out' => Carbon::parse('2026-09-28 13:30', 'Europe/Paris')->toIso8601String(), 'reason' => 'oubli'])->assertStatus(422);
        $this->assertStringContainsString('13:00', $r->json('message'));
        // an authorised correction inside its own slot works
        $this->as($this->owner)->putJson("/api/workforce/time-entries/{$a->id}", ['clock_out' => Carbon::parse('2026-09-28 12:30', 'Europe/Paris')->toIso8601String(), 'reason' => 'oubli'])->assertOk();
        $this->assertSame(270, $a->fresh()->total_worked_minutes);
        $this->assertSame(240, $b->fresh()->total_worked_minutes);

        // manual periods : overlapping refused (422, not 500), a free evening slot accepted
        $this->as($this->owner)->postJson('/api/workforce/time-entries', ['employee_id' => $this->karim->id, 'date' => '2026-09-28', 'clock_in' => Carbon::parse('2026-09-28 16:00', 'Europe/Paris')->toIso8601String(), 'clock_out' => Carbon::parse('2026-09-28 19:00', 'Europe/Paris')->toIso8601String(), 'reason' => 'Saisie du chef (ADR-910 : motif obligatoire)'])->assertStatus(422);
        $this->as($this->owner)->postJson('/api/workforce/time-entries', ['employee_id' => $this->karim->id, 'date' => '2026-09-28', 'clock_in' => Carbon::parse('2026-09-28 19:00', 'Europe/Paris')->toIso8601String(), 'clock_out' => Carbon::parse('2026-09-28 21:00', 'Europe/Paris')->toIso8601String(), 'reason' => 'Saisie du chef (ADR-910 : motif obligatoire)'])->assertCreated();
        // clocking in "now" inside a period corrected into the future is refused too
        $this->at('2026-09-28 20:00');
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'web'])->assertStatus(422);
        $this->assertSame(3, TimeEntry::where('employee_id', $this->karim->id)->count());
    }

    public function test_a_night_period_across_midnight_stays_current_and_dst_is_measured_on_instants(): void
    {
        // night of the change to winter time (25 Oct 2026, 03:00 → 02:00) : 22:00 → 06:00 local = 9 real hours
        $this->at('2026-10-24 22:00');
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'web'])->assertCreated()->assertJsonPath('date', fn ($d) => str_starts_with($d, '2026-10-24'));
        $this->at('2026-10-25 01:30');
        $me = $this->me($this->karimU);
        $this->assertSame('working', $me['today_clock']['status']);   // the running night period, not a « forgotten » one
        $this->assertNull($me['open_entry']);
        $this->at('2026-10-25 06:00');
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-out', ['channel' => 'web'])->assertSuccessful();
        $e = TimeEntry::where('employee_id', $this->karim->id)->first();
        $this->assertSame('2026-10-24', $e->date->toDateString());
        $this->assertSame(540, $e->total_worked_minutes);

        // a period left open for more than a day is a forgotten clock-out : no new period until it is corrected
        $this->at('2026-10-26 09:00');
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'web'])->assertCreated();
        $this->at('2026-10-27 10:00');
        $me = $this->me($this->karimU);
        $this->assertNotNull($me['open_entry']);
        $this->assertFalse($me['day']['can_start_period']);
        $this->assertSame([], $me['day']['periods']);
    }

    public function test_only_the_hourly_mode_offers_a_new_period_and_tenants_are_isolated(): void
    {
        $this->at('2026-09-28 08:00');
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'web'])->assertCreated();
        $this->at('2026-09-28 12:00');
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-out', ['channel' => 'web'])->assertSuccessful();
        $entry = TimeEntry::where('employee_id', $this->karim->id)->first();

        // mode B from today on : no clock at all (the engine refuses ; the portal hides the button via the policy)
        $b = $this->as($this->owner)->postJson('/api/workforce/time-policies', ['name' => 'Jour', 'mode' => 'B', 'channels' => ['web']])->assertCreated()->json('policy.id');
        $this->as($this->owner)->postJson('/api/workforce/time-policies/assign', ['scope' => 'employee', 'scope_id' => $this->karim->id, 'policy_id' => $b, 'effective_from' => '2026-09-28', 'reason' => 'test'])->assertSuccessful();
        $this->at('2026-09-28 13:30');
        $this->assertSame('B', $this->me($this->karimU)['time_policy']['mode']);
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'web'])->assertStatus(422);

        // another company cannot correct nor read this period
        $other = $this->company('b');
        $intruder = $this->member($other, 'owner');
        $this->actingAs($intruder)->withHeaders(['X-Company-Id' => $other->id])->putJson("/api/workforce/time-entries/{$entry->id}", ['clock_out' => now()->toIso8601String(), 'reason' => 'x'])->assertNotFound();
        $this->assertSame(240, $entry->fresh()->total_worked_minutes);
    }

    public function test_every_workforce_topic_is_declared_installed_and_checked_before_deploying(): void
    {
        // every topic the Workforce code sends (literal or by stage / planning event) is declared in the registry
        \App\Core\Notifications\NotificationTopicRegistry::boot();
        $declared = array_keys(\App\Core\Notifications\NotificationTopicRegistry::all());
        $sent = ['workforce.request_reminded', 'workforce.request_escalated', 'workforce.planning_published', 'workforce.planning_changed'];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Modules/Workforce'))) as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                preg_match_all("/NotificationDispatcher::send\(\s*(?:topicKey:\s*)?'(workforce\.[a-z_]+)'\s*[,)]/", file_get_contents($f->getPathname()), $m);
                $sent = array_merge($sent, $m[1]);
            }
        }
        $this->assertNotEmpty($sent);
        $this->assertSame([], array_values(array_diff(array_unique($sent), $declared)));

        // installed by the seeding system:sync runs (setUp) : the deployment prerequisite passes, workforce topics translated
        $this->artisan('notifications:check-topics')->assertSuccessful();
        foreach (array_filter($declared, fn ($k) => str_starts_with($k, 'workforce.')) as $k) {
            foreach (['fr', 'en'] as $loc) {
                $this->assertNotSame('notifications.'.str_replace('.', '_', $k).'.title', __('notifications.'.str_replace('.', '_', $k).'.title', [], $loc), "{$k} {$loc}");
            }
        }
        // a topic missing in the database stops the deployment
        \App\Core\Notifications\NotificationTopic::whereKey('workforce.request_decided')->delete();
        $this->artisan('notifications:check-topics')->assertFailed();
    }
}
