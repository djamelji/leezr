<?php

namespace Tests\Feature;

use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyPermissionCatalog;
use App\Company\RBAC\CompanyRole;
use App\Core\Home\HomeContext;
use App\Core\Home\HomePriority;
use App\Core\Models\Company;
use App\Core\Models\Membership;
use App\Core\Models\User;
use App\Core\Workforce\CoverageRequirement;
use App\Core\Workforce\Department;
use App\Core\Workforce\Employee;
use App\Core\Workforce\Shift;
use App\Modules\Workforce\Planning\Home\PlanningHomePriorities;
use App\Modules\Workforce\ReadModels\HomePrioritiesReadModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * R2.3 LEEZR ONE — the company home's additive backend contracts (FRAMING.md §1, gaps G2–G7, ChatGPT answers Q1/Q5/Q6) :
 *   G2/Q6  the HR cockpit's « summary » view : same figures as the full reading, without its lists or names ;
 *   G4/Q1  the planning coverage is read inside the reader's planning perimeter (a team manager : their team only) ;
 *   G5     a priority may carry its first subject (who / what / when), optional, read from its own source ;
 *   G6/Q5  « Planning de demain » : only the REAL staffing needs tomorrow's planning does not fill, never inferred ;
 *   G3/G7  the shipments emit live events ; the day's departures by hour feed the day timeline.
 */
class R23CompanyHomeContractsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Department $deptA;

    private Department $deptB;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-02 08:00:00'); // a Monday, 09:00 in Paris
        Model::unguard();
        \App\Core\Jobdomains\Jobdomain::create(['key' => 'logistique', 'label' => 'L', 'default_modules' => ['workforce', 'workforce_planning']]);
        \App\Core\Markets\Market::create(['key' => 'FR', 'name' => 'France', 'currency' => 'EUR', 'locale' => 'fr-FR', 'timezone' => 'Europe/Paris', 'vat_rate_bps' => 2000, 'dial_code' => '+33', 'flag_code' => 'fr', 'flag_svg' => '']);
        foreach (['workforce', 'workforce_planning'] as $m) {
            \App\Core\Modules\PlatformModule::create(['key' => $m, 'name' => $m, 'is_enabled_globally' => true]);
        }
        CompanyPermissionCatalog::sync();
        $this->company = Company::create(['name' => 'Home', 'slug' => 'r23-home', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        foreach (['workforce', 'workforce_planning'] as $m) {
            \App\Core\Modules\CompanyModuleActivationReason::create(['company_id' => $this->company->id, 'module_key' => $m, 'reason' => \App\Core\Modules\CompanyModuleActivationReason::REASON_DIRECT]);
        }
        $this->deptA = Department::create(['company_id' => $this->company->id, 'name' => 'Quai A']);
        $this->deptB = Department::create(['company_id' => $this->company->id, 'name' => 'Quai B']);
        Model::reguard();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(string $first, ?Department $dept = null, ?int $managerId = null, ?User $user = null): Employee
    {
        return Employee::create(['company_id' => $this->company->id, 'first_name' => $first, 'last_name' => 'Test', 'status' => Employee::STATUS_ACTIVE,
            'hire_date' => '2024-01-01', 'department_id' => $dept?->id, 'manager_id' => $managerId, 'user_id' => $user?->id]);
    }

    private function shift(Employee $e, string $date, string $in, string $out): Shift
    {
        return Shift::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'employee_id' => $e->id, 'date' => $date,
            'start_at' => "{$date} {$in}:00", 'end_at' => "{$date} {$out}:00", 'timezone' => 'Europe/Paris',
            'status' => Shift::STATUS_PUBLISHED, 'published_at' => now()]);
    }

    private function requirement(Department $dept, string $date, string $label, int $headcount = 1): CoverageRequirement
    {
        return CoverageRequirement::create(['company_id' => $this->company->id, 'label' => $label, 'date' => $date, 'start_time' => '06:00',
            'end_time' => '14:00', 'department_id' => $dept->id, 'headcount' => $headcount, 'priority' => 'normal', 'enabled' => true]);
    }

    private function user(array $perms): User
    {
        $u = User::factory()->create();
        $role = CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r-'.uniqid(), 'name' => 'R', 'is_system' => false, 'is_administrative' => false]);
        $role->permissions()->sync(CompanyPermission::whereIn('key', $perms)->pluck('id')->toArray());
        Membership::create(['user_id' => $u->id, 'company_id' => $this->company->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    private function owner(): User
    {
        $u = User::factory()->create();
        Membership::create(['user_id' => $u->id, 'company_id' => $this->company->id, 'role' => 'owner']);

        return $u;
    }

    private function home(User $user): HomeContext
    {
        $request = Request::create('/api/dashboard/priorities');
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('company', $this->company);
        $request->attributes->set('company_id', $this->company->id);

        return HomeContext::fromRequest($request);
    }

    public function test_g2_the_cockpit_summary_has_the_same_figures_without_lists_or_names(): void
    {
        $a = $this->employee('Ana', $this->deptA);
        $b = $this->employee('Bob', $this->deptA);
        $this->shift($a, '2026-11-02', '08:00', '16:00');
        $this->shift($b, '2026-11-02', '14:00', '22:00');
        $h = ['X-Company-Id' => $this->company->id];
        $this->actingAs($this->owner());

        $full = $this->getJson('/api/workforce/cockpit', $h)->assertOk()->json();
        $sum = $this->getJson('/api/workforce/cockpit?view=summary', $h)->assertOk()->json();

        $this->assertSame('summary', $sum['view']);
        $this->assertSame($full['headcount'], $sum['headcount']);
        $this->assertSame($full['expected'], $sum['expected']);
        $this->assertSame(count($full['present']), $sum['present_count']);
        $this->assertSame(count($full['late']), $sum['late_count']);
        $this->assertSame(array_column($full['today'], 'start'), array_column($sum['today'], 'start'));
        $this->assertSame(array_column($full['today'], 'state'), array_column($sum['today'], 'state'));
        foreach (['filters', 'people_state', 'deadlines', 'present', 'anomalies', 'documents_to_review'] as $heavy) {
            $this->assertArrayNotHasKey($heavy, $sum, "the summary does not build « {$heavy} »");
        }
        $this->assertStringNotContainsString('Ana', json_encode($sum), 'no person name in the summary');
        $this->assertSame('Europe/Paris', $sum['timezone']);
    }

    public function test_q1_coverage_is_read_inside_the_readers_planning_perimeter(): void
    {
        $managerUser = $this->user(['workforce.view', 'workforce.planning_view']);
        $boss = $this->employee('Chef', $this->deptA, null, $managerUser);
        $report = $this->employee('Rita', $this->deptA, $boss->id);
        $other = $this->employee('Omar', $this->deptB);
        $this->shift($report, '2026-11-03', '06:00', '14:00');
        $this->shift($other, '2026-11-03', '06:00', '14:00');
        $reqA = $this->requirement($this->deptA, '2026-11-03', 'Tournée Rungis', 2);
        $reqB = $this->requirement($this->deptB, '2026-11-03', 'Quai B matin');
        $h = ['X-Company-Id' => $this->company->id];
        $url = '/api/workforce/planning/coverage/summary?from=2026-11-03&to=2026-11-03';

        $company = $this->actingAs($this->owner())->getJson($url, $h)->assertOk()->json();
        $this->assertEqualsCanonicalizing([$reqA->id, $reqB->id], array_column($company['requirements'], 'requirement_id'));
        $this->assertSame(3, $company['daily']['2026-11-03']['needed']);

        $team = $this->actingAs($managerUser)->getJson($url, $h)->assertOk()->json();
        $this->assertSame([$reqA->id], array_column($team['requirements'], 'requirement_id'), 'the other team\'s need is not in a team perimeter');
        $this->assertSame(2, $team['daily']['2026-11-03']['needed']);
        $this->assertSame(1, $team['daily']['2026-11-03']['assigned'], 'only the reader\'s people cover');
    }

    public function test_q5_planning_tomorrow_lists_only_real_unfilled_needs(): void
    {
        $owner = $this->owner();
        $this->assertSame([], app(PlanningHomePriorities::class)->priorities($this->home($owner)), 'no declared need : nothing is inferred');

        $e = $this->employee('Lucas', $this->deptA);
        $this->shift($e, '2026-11-03', '06:00', '14:00');
        $this->requirement($this->deptA, '2026-11-03', 'Tournée Rungis', 2);
        $items = app(PlanningHomePriorities::class)->priorities($this->home($owner));
        $this->assertCount(1, $items);
        $this->assertSame('planning_gaps_tomorrow', $items[0]['key']);
        $this->assertSame(1, $items[0]['count'], 'one assignment to complete');
        $this->assertSame(['subject' => 'Tournée Rungis', 'detail' => '06:00', 'due_at' => '2026-11-03'], array_intersect_key($items[0], array_flip(HomePriority::DETAIL)));
        $this->assertSame(['name' => 'company-workforce-planning', 'query' => ['date' => '2026-11-03']], $items[0]['to']);

        $this->shift($this->employee('Malik', $this->deptA), '2026-11-03', '06:00', '14:00');
        $this->assertSame([], app(PlanningHomePriorities::class)->priorities($this->home($owner)), 'filled : no priority');
        $this->assertSame([], app(PlanningHomePriorities::class)->priorities($this->home($this->user(['workforce.view']))), 'no planning right : nothing');
    }

    public function test_g5_a_priority_names_its_first_subject_and_the_enrichment_is_optional(): void
    {
        $this->assertSame(['key', 'count', 'severity', 'icon', 'to', 'space'], array_keys(HomePriority::make('k', 1, 'info', 'i', [], 'team')));
        $this->assertSame(['subject' => 'X'], HomePriority::enrich(['subject' => 'X', 'detail' => '', 'amount' => '12', 'due_at' => null]));

        Employee::create(['company_id' => $this->company->id, 'first_name' => 'Lucas', 'last_name' => 'Bernard', 'status' => Employee::STATUS_ACTIVE, 'hire_date' => '2027-01-04']);
        $owner = $this->owner();
        $request = $this->home($owner)->request;
        $row = collect(HomePrioritiesReadModel::forRequest($request)['priorities'])->firstWhere('key', 'onboarding_incomplete');
        $this->assertSame(['subject' => 'Lucas Bernard', 'detail' => 'arrival', 'due_at' => '2027-01-04'], array_intersect_key($row, array_flip(HomePriority::DETAIL)));
    }

    public function test_g3_g7_shipments_announce_their_changes_and_feed_the_days_departures(): void
    {
        \App\Core\Modules\PlatformModule::create(['key' => 'logistics_shipments', 'name' => 'S', 'is_enabled_globally' => true]);
        $user = $this->owner();
        $s = \App\Modules\Logistics\Shipments\UseCases\CreateShipment::handle($this->company, $user, ['scheduled_at' => '2026-11-02 06:30']);
        \App\Modules\Logistics\Shipments\UseCases\CreateShipment::handle($this->company, $user, ['scheduled_at' => '2026-11-02 06:45']);
        \App\Modules\Logistics\Shipments\UseCases\CreateShipment::handle($this->company, $user, ['scheduled_at' => '2026-11-02 14:00']);
        \App\Modules\Logistics\Shipments\UseCases\ChangeShipmentStatus::handle($this->company, $s->id, \App\Core\Models\Shipment::STATUS_PLANNED);

        $types = \App\Core\Live\DomainEvent::query()->where('company_id', $this->company->id)->orderBy('seq')->pluck('type')->all();
        $this->assertSame(['shipment.created', 'shipment.created', 'shipment.created', 'shipment.status_changed'], $types);
        $this->assertSame(['permission' => 'shipments.view'], \App\Core\Live\DomainEvent::query()->where('type', 'shipment.status_changed')->value('audience'));

        $data = (new \App\Modules\Dashboard\Widgets\ShipmentsTodayWidget)->resolve(['company_id' => $this->company->id])['data'];
        $this->assertSame(3, $data['count']);
        $this->assertSame([['at' => '06:00', 'count' => 2, 'delivered' => 0], ['at' => '14:00', 'count' => 1, 'delivered' => 0]], $data['departures'], 'hours of the company\'s wall clock');
    }
}
