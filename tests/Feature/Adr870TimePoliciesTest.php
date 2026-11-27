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
 * ADR-870 (Workforce 6.0 phase 4) — time-tracking policies: inheritance employee > position > Company > built-in,
 * Market floors (mode C substitute, days counting only on forfait_jours), enforcement in the single clock engine,
 * proportionate geolocation (off stores nothing, conditional accepts a refusal, required refuses), site QR proof,
 * mode B declarations validated through the inbox, coordinates behind a dedicated right with an access log, purge.
 */
class Adr870TimePoliciesTest extends TestCase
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

    private function policy(array $data): int
    {
        return $this->as($this->owner)->postJson('/api/workforce/time-policies', $data + ['channels' => ['web', 'mobile', 'qr']])->assertCreated()->json('policy.id');
    }

    public function test_inheritance_is_dated_and_the_most_specific_level_wins(): void
    {
        $this->assertSame('builtin', TimePolicyResolver::at($this->karim)['origin']);
        $company = $this->policy(['name' => 'Entreprise', 'mode' => 'A']);
        $daily = $this->policy(['name' => 'Exploitation', 'mode' => 'B']);
        $this->assertSame('company', TimePolicyResolver::at($this->karim)['origin'], 'the first policy is the Company default');

        // position change is dated: from 01/10 the ops position is in B
        $this->as($this->owner)->postJson('/api/workforce/time-policies/assign', ['scope' => 'job_role', 'scope_id' => $this->ops->id, 'policy_id' => $daily, 'effective_from' => '2026-10-01'])->assertCreated();
        $this->karim->forceFill(['job_role_id' => $this->ops->id])->save();
        $this->assertSame('A', TimePolicyResolver::at($this->karim, '2026-09-30')['mode'], 'before the date: still clocking');
        $oct = TimePolicyResolver::at($this->karim, '2026-10-01');
        $this->assertSame(['B', 'job_role'], [$oct['mode'], $oct['origin']]);
        $this->assertSame('hours', $oct['counting'], 'hourly contract: mode B is a declaration modality, counting stays in hours');
        // C2.3 — on an hourly contract mode B IS the declaration of hours (hourly tracking kept) : no position exempts from it
        $this->assertSame('hours', $oct['tracking']);
        $this->assertFalse($oct['eligible_days']);

        // an individual exception touches nobody else; never retroactive; restore closes it at a date
        $this->as($this->owner)->postJson('/api/workforce/time-policies/assign', ['scope' => 'employee', 'scope_id' => $this->lea->id, 'policy_id' => $daily, 'effective_from' => '2026-09-01', 'reason' => 'x'])->assertStatus(422);
        $this->as($this->owner)->postJson('/api/workforce/time-policies/assign', ['scope' => 'employee', 'scope_id' => $this->lea->id, 'policy_id' => $daily, 'effective_from' => '2026-09-28'])->assertStatus(422); // reason required
        $this->as($this->owner)->postJson('/api/workforce/time-policies/assign', ['scope' => 'employee', 'scope_id' => $this->lea->id, 'policy_id' => $daily, 'effective_from' => '2026-09-28', 'reason' => 'Mission bureau'])->assertCreated();
        $this->assertSame('employee', TimePolicyResolver::at($this->lea)['origin']);
        $this->assertSame('company', TimePolicyResolver::at($this->karim, '2026-09-28')['origin']);
        $this->as($this->owner)->postJson('/api/workforce/time-policies/assign', ['scope' => 'employee', 'scope_id' => $this->lea->id, 'policy_id' => null, 'effective_from' => '2026-09-30'])->assertOk();
        $this->assertSame('employee', TimePolicyResolver::at($this->lea, '2026-09-29')['origin'], 'history kept');
        $this->assertSame('company', TimePolicyResolver::at($this->lea, '2026-09-30')['origin'], 'inherited again');
        $this->assertSame(1, $company);
    }

    /** ADR-886 — a policy created from the library (as_default=false) never silently becomes the company rule. */
    /** Step 6 (ADR-909) — each level changes what the EMPLOYEE sees in « Mon temps », and an ACCESS role changes nothing. */
    public function test_levels_reach_the_employee_space_and_an_access_role_never_changes_tracking_or_contract(): void
    {
        $mine = fn () => $this->as($this->karimU)->getJson('/api/workforce/me/tracking')->assertOk()->json('effective');
        $this->assertSame('builtin', $mine()['origin']);
        $this->policy(['name' => 'Entreprise', 'mode' => 'A']);
        $this->assertSame(['A', 'company', 'clock'], [$mine()['mode'], $mine()['origin'], $mine()['tracking']]);
        $daily = $this->policy(['name' => 'Déclaratif', 'mode' => 'B']);
        $this->as($this->owner)->postJson('/api/workforce/time-policies/assign', ['scope' => 'job_role', 'scope_id' => $this->driver->id, 'policy_id' => $daily, 'effective_from' => '2026-09-28'])->assertCreated();
        $this->assertSame(['B', 'job_role', 'hours'], [$mine()['mode'], $mine()['origin'], $mine()['tracking']], 'the position default reaches Karim : he declares his hours');
        $clock = $this->policy(['name' => 'Pointage individuel', 'mode' => 'A']);
        $this->as($this->owner)->postJson('/api/workforce/time-policies/assign', ['scope' => 'employee', 'scope_id' => $this->karim->id, 'policy_id' => $clock, 'effective_from' => '2026-09-28', 'reason' => 'Travail sur site client'])->assertCreated();
        $this->assertSame(['A', 'employee', 'clock'], [$mine()['mode'], $mine()['origin'], $mine()['tracking']], 'the individual file wins');

        // an ACCESS role (RBAC) is not a regime : giving Karim a manager's rights changes neither his tracking nor his contract
        $contract = \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('employee_id', $this->karim->id)->first()->only(['work_model_key', 'weekly_hours', 'contract_type', 'status']);
        $role = CompanyRole::create(['company_id' => $this->c->id, 'key' => 'mgr'.uniqid(), 'name' => 'Manager', 'is_administrative' => true]);
        $role->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.view', 'workforce.time_manage'])->pluck('id')->all());
        $this->c->memberships()->where('user_id', $this->karimU->id)->update(['company_role_id' => $role->id]);
        $this->assertSame(['A', 'employee'], [$mine()['mode'], $mine()['origin']]);
        $this->assertSame($contract, \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('employee_id', $this->karim->id)->first()->only(['work_model_key', 'weekly_hours', 'contract_type', 'status']));
    }

    public function test_a_library_policy_does_not_replace_the_company_rule_silently(): void
    {
        $this->policy(['name' => 'Livreurs', 'mode' => 'B', 'as_default' => false]);
        $this->assertSame('builtin', TimePolicyResolver::at($this->karim)['origin'], 'the company keeps the built-in rule');
        $this->assertFalse(\App\Core\Workforce\TimePolicy::withoutGlobalScopes()->where('company_id', $this->c->id)->where('is_default', true)->exists());
    }

    public function test_market_floors_are_enforced(): void
    {
        $this->as($this->owner)->postJson('/api/workforce/time-policies', ['name' => 'Sans', 'mode' => 'C'])->assertStatus(422)->assertJsonValidationErrors('substitution');
        $this->as($this->owner)->postJson('/api/workforce/time-policies', ['name' => 'Geo', 'mode' => 'A', 'geolocation' => 'required'])->assertStatus(422)->assertJsonValidationErrors('geo_justification');
        $this->policy(['name' => 'Sans', 'mode' => 'C', 'substitution' => 'collective_schedule_posted']);
        $this->assertSame('C', TimePolicyResolver::at($this->karim)['mode']);

        // the Market withdraws the mechanism → the policy is « to review », the closest compliant mode applies
        \App\Core\Markets\MarketRuleSet::where('rule_key', 'time.mode_c_substitutes')->update(['value' => ['mechanisms' => []]]);
        $p = TimePolicyResolver::at($this->karim);
        $this->assertSame('A', $p['mode']);
        $this->assertContains('mode_c_without_substitute', $p['conflicts']);
    }

    public function test_the_single_clock_engine_obeys_the_policy(): void
    {
        // mode C: no clocking, whatever the channel; the portal knows
        $this->policy(['name' => 'Sans', 'mode' => 'C', 'substitution' => 'collective_schedule_posted']);
        $this->as($this->karimU)->getJson('/api/workforce/me')->assertOk()->assertJsonPath('time_policy.mode', 'C');
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'web'])->assertStatus(422);

        // mode B for Léa's position: clocking refused, declaring accepted
        $daily = $this->policy(['name' => 'Jour', 'mode' => 'B']);
        $this->as($this->owner)->postJson('/api/workforce/time-policies/assign', ['scope' => 'job_role', 'scope_id' => $this->driver->id, 'policy_id' => $daily, 'effective_from' => '2026-09-28'])->assertCreated();
        $this->as($this->leaU)->postJson('/api/workforce/me/clock-in', ['channel' => 'web'])->assertStatus(422);

        // mode A with only « mobile »: web refused, mobile accepted
        $mobile = $this->as($this->owner)->postJson('/api/workforce/time-policies', ['name' => 'Appli', 'mode' => 'A', 'channels' => ['mobile']])->json('policy.id');
        $this->as($this->owner)->postJson('/api/workforce/time-policies/assign', ['scope' => 'employee', 'scope_id' => $this->karim->id, 'policy_id' => $mobile, 'effective_from' => '2026-09-28', 'reason' => 'Terrain'])->assertCreated();
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'web'])->assertStatus(422);
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'mobile'])->assertCreated()->assertJsonPath('source', 'mobile');
        $this->assertSame(0, TimeEntryPosition::count(), 'geolocation off: nothing stored even if a device sends a position');
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-out', ['channel' => 'mobile', 'position' => ['lat' => 45.7, 'lng' => 4.85]])->assertOk();
        $this->assertSame(0, TimeEntryPosition::count());
    }

    public function test_geolocation_is_proportionate_and_coordinates_are_protected(): void
    {
        $site = WorkLocation::create(['company_id' => $this->c->id, 'name' => 'Dépôt Lyon', 'type' => 'internal', 'latitude' => 45.7578, 'longitude' => 4.8320, 'geo_radius_m' => 200]);
        $cond = $this->policy(['name' => 'Chauffeur', 'mode' => 'A', 'geolocation' => 'conditional']);

        // refusal accepted, flagged for review
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-in', ['channel' => 'mobile'])->assertCreated()->assertJsonPath('position_status', 'no_position');
        $this->as($this->karimU)->postJson('/api/workforce/me/clock-out', ['channel' => 'mobile', 'position' => ['lat' => 45.75791, 'lng' => 4.83213, 'accuracy' => 25]])->assertOk()->assertJsonPath('position_status', 'in_zone');
        $pos = TimeEntryPosition::where('event', 'clock_out')->first();
        $this->assertSame('45.7579', (string) $pos->latitude, 'rounded, zone control only');
        $this->assertSame('2026-11-27', $pos->purge_after->toDateString(), 'Market retention (60 days)');
        $this->as($this->leaU)->postJson('/api/workforce/me/clock-in', ['channel' => 'mobile', 'position' => ['lat' => 48.85, 'lng' => 2.35, 'accuracy' => 20]])->assertCreated()->assertJsonPath('position_status', 'out_of_zone');

        // required: refused without position, the site QR is an alternative proof of place
        $this->as($this->owner)->putJson("/api/workforce/time-policies/{$cond}", ['name' => 'Chauffeur', 'mode' => 'A', 'channels' => ['web', 'mobile', 'qr'], 'geolocation' => 'required', 'geo_justification' => 'Interventions sur sites clients'])->assertOk();
        $this->as($this->leaU)->postJson('/api/workforce/me/clock-out', ['channel' => 'mobile'])->assertStatus(422);
        $token = $this->as($this->owner)->postJson("/api/workforce/locations/{$site->id}/site-qr")->assertOk()->json('token');
        $this->as($this->leaU)->postJson('/api/workforce/me/clock-out', ['site' => $token])->assertOk()->assertJsonPath('position_status', 'site_verified');
        $this->as($this->leaU)->postJson('/api/workforce/me/clock-in', ['site' => $site->id.'.'.str_repeat('a', 64)])->assertStatus(422);

        // coordinates: dedicated right only, every read logged; another company never
        $entry = TimeEntry::where('employee_id', $this->karim->id)->first();
        $manager = $this->member($this->c, 'user', ['workforce.view', 'workforce.timesheet_view']);
        $this->as($manager)->getJson("/api/workforce/time-entries/{$entry->id}/position")->assertForbidden();
        $this->as($this->owner)->getJson("/api/workforce/time-entries/{$entry->id}/position")->assertOk()->assertJsonPath('positions.1.zone_status', 'in_zone');
        $this->assertDatabaseHas('company_audit_logs', ['company_id' => $this->c->id, 'action' => 'workforce.time_position.viewed']);
        $b = $this->company('b');
        $intruder = $this->member($b, 'owner');
        $this->actingAs($intruder)->withHeaders(['X-Company-Id' => $b->id])->getJson("/api/workforce/time-entries/{$entry->id}/position")->assertNotFound();

        // purge: positions go, punches stay
        Carbon::setTestNow('2026-11-28 08:00:00');
        $this->artisan('workforce:purge-time-positions')->assertSuccessful();
        $this->assertSame(0, TimeEntryPosition::count());
        $this->assertSame(2, TimeEntry::where('company_id', $this->c->id)->count());
    }

    public function test_mode_b_declarations_flow_through_the_inbox(): void
    {
        $daily = $this->policy(['name' => 'Jour', 'mode' => 'B', 'half_day_allowed' => false, 'correction_delay_days' => 3]);
        $this->as($this->leaU)->postJson('/api/workforce/me/day-declarations', ['date' => '2026-09-29', 'kind' => 'worked'])->assertStatus(422); // future
        $this->as($this->leaU)->postJson('/api/workforce/me/day-declarations', ['date' => '2026-09-20', 'kind' => 'worked'])->assertStatus(422); // too late
        $this->as($this->leaU)->postJson('/api/workforce/me/day-declarations', ['date' => '2026-09-28', 'kind' => 'half_am'])->assertStatus(422); // half day not allowed
        // C2.3 — an hourly contract declares its HOURS (start, end, break) : a worked day without them is refused
        $this->as($this->leaU)->postJson('/api/workforce/me/day-declarations', ['date' => '2026-09-28', 'kind' => 'worked'])->assertStatus(422);
        $d = $this->as($this->leaU)->postJson('/api/workforce/me/day-declarations', ['date' => '2026-09-28', 'kind' => 'worked', 'start_time' => '08:30', 'end_time' => '17:00', 'break_minutes' => 60])
            ->assertCreated()->json('declaration');
        $this->assertSame([450, 'hours'], [$d['worked_minutes'], $d['counting']]);
        $this->assertSame('declared', $d['status']);

        $item = collect($this->as($this->owner)->getJson('/api/workforce/requests')->assertOk()->json('items'))->firstWhere('type', 'day_declaration');
        $this->assertSame($d['id'], $item['id']);
        $this->as($this->leaU)->postJson("/api/workforce/day-declarations/{$d['id']}/decide", ['approve' => true, 'expected_version' => $d['version']])->assertForbidden();
        $this->as($this->owner)->postJson('/api'.$item['actions'][0]['url'], $item['actions'][0]['body'] + ['expected_version' => $item['version']])->assertOk()->assertJsonPath('declaration.status', 'approved');
        $this->as($this->owner)->postJson('/api'.$item['actions'][0]['url'], $item['actions'][0]['body'] + ['expected_version' => $item['version']])->assertStatus(409);
        $this->assertSame(1, \App\Core\Live\DomainEvent::where('type', 'time.day_approved')->count());
        // ADR-895 — the employee RECEIVES the decision (in-app notification on her account, nobody else)
        // (topics are seeded in production by the system sync ; here, explicitly)
        $sent = \Illuminate\Support\Facades\DB::table('notification_events')->where('topic_key', 'workforce.request_decided')->get();
        $this->assertCount(1, $sent);
        $this->assertSame($this->leaU->id, (int) $sent->first()->recipient_id);

        // auto validation
        $this->as($this->owner)->putJson("/api/workforce/time-policies/{$daily}", ['name' => 'Jour', 'mode' => 'B', 'validation' => 'auto'])->assertOk();
        $this->as($this->karimU)->postJson('/api/workforce/me/day-declarations', ['date' => '2026-09-28', 'kind' => 'rest'])->assertCreated()->assertJsonPath('declaration.status', 'approved');
        $this->assertSame(1, DayDeclaration::where('status', 'approved')->where('employee_id', $this->karim->id)->count());
    }

    public function test_provider_channels_are_never_claimed_without_a_configured_provider(): void
    {
        $this->policy(['name' => 'Messageries', 'mode' => 'A', 'channels' => ['web', 'whatsapp', 'telegram']]);
        $p = TimePolicyResolver::at($this->karim);
        $this->assertSame(['web'], $p['channels']);
        $this->assertSame(['whatsapp', 'telegram'], $p['unavailable_channels']);
        $channels = collect($this->as($this->owner)->getJson('/api/workforce/time-policies')->assertOk()->json('channels'))->pluck('available', 'key')->all();
        $this->assertFalse($channels['whatsapp']);
        $this->assertFalse($channels['telegram']);
        $this->assertTrue($channels['qr']);
        // ADR-914 A (DP-4 = b) — the general consultation right alone reads no setting ; a configuring right reads them
        $this->as($this->member($this->c, 'user', ['workforce.view']))->getJson('/api/workforce/time-policies')->assertForbidden();
        // a configuring right is delegable to an administrative role only (delegation policy) ; it reads, never writes policies
        $readerRole = CompanyRole::create(['company_id' => $this->c->id, 'key' => 'r'.uniqid(), 'name' => 'Settings', 'is_administrative' => true]);
        $readerRole->syncPermissionsSafe(CompanyPermission::whereIn('key', ['workforce.view', 'settings.manage'])->pluck('id')->all());
        $reader = User::factory()->create();
        $this->c->memberships()->create(['user_id' => $reader->id, 'role' => 'user', 'company_role_id' => $readerRole->id]);
        $this->as($reader)->getJson('/api/workforce/time-policies')->assertOk();
        $this->as($reader)->postJson('/api/workforce/time-policies', ['name' => 'X', 'mode' => 'A'])->assertForbidden();
    }
}
