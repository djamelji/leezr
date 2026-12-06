<?php

namespace Tests\Feature;

use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentSituation;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-939 (ADR-937 P1-A) — the dated situation of a person, derived from recorded facts ; four views of the people list ;
 * workforce counts and global search consistent with them. A departed person is never deleted nor listed « in post ».
 */
class Adr939EmploymentSituationTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->presenceCompany();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function emp(string $first, array $attrs): Employee
    {
        return Employee::withoutGlobalScopes()->create($attrs + ['company_id' => $this->co->id, 'first_name' => $first, 'last_name' => 'Sit', 'status' => 'active', 'hire_date' => '2025-01-06']);
    }

    private function people(array $q = []): array
    {
        return $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->getJson('/api/company/people?'.http_build_query($q + ['per_page' => 100]))->assertOk()->json();
    }

    private function fixtures(): void
    {
        $this->emp('Active', []);
        $this->emp('Absent', ['status' => 'on_leave']);
        $this->emp('Suspended', ['status' => 'suspended']);
        $this->emp('Future', ['hire_date' => '2027-01-04']);
        $this->emp('Recruit', ['status' => 'inactive', 'preparatory_at' => now(), 'hire_date' => '2026-12-15']);
        $this->emp('Leaving', ['status' => 'terminated', 'termination_date' => '2026-12-31']); // exit recorded early
        $this->emp('Lastday', ['status' => 'terminated', 'termination_date' => '2026-12-10']);
        $this->emp('Gone', ['status' => 'terminated', 'termination_date' => '2026-11-30']);
    }

    public function test_the_situation_is_derived_from_the_dates(): void
    {
        $this->fixtures();
        $s = fn ($n) => EmploymentSituation::of(Employee::withoutGlobalScopes()->where('first_name', $n)->first(), CarbonImmutable::parse('2026-12-10'));
        $this->assertSame(['active', 'in_post'], [$s('Active')['situation'], $s('Active')['view']]);
        $this->assertSame(['absent', 'in_post'], [$s('Absent')['situation'], $s('Absent')['view']], 'leave is never an exit');
        $this->assertSame('absent', $s('Suspended')['situation']);
        $this->assertSame(['arriving', 'arrivals', '2027-01-04'], array_values($s('Future')));
        $this->assertSame(['arriving', 'arrivals', '2026-12-15'], array_values($s('Recruit')));
        $this->assertSame(['departing', 'departures', '2026-12-31'], array_values($s('Leaving')), 'the person works until the end date');
        $this->assertSame('departing', $s('Lastday')['situation'], 'the last day is still worked');
        $this->assertSame(['former', 'former', '2026-11-30'], array_values($s('Gone')));
    }

    public function test_the_people_list_has_four_views_and_never_shows_former_staff_in_post(): void
    {
        $this->fixtures();
        $names = fn (array $r) => collect($r['data'])->pluck('name')->map(fn ($n) => explode(' ', $n)[0])->sort()->values()->all();
        $in = $this->people(['view' => 'in_post']);
        $this->assertSame(['Absent', 'Active', 'Suspended'], array_values(array_intersect($names($in), ['Absent', 'Active', 'Suspended', 'Gone', 'Leaving', 'Future', 'Recruit', 'Lastday'])));
        $this->assertSame(['Future', 'Recruit'], $names($this->people(['view' => 'arrivals'])));
        $this->assertSame(['Lastday', 'Leaving'], $names($this->people(['view' => 'departures'])));
        $former = $this->people(['view' => 'former']);
        $this->assertSame(['Gone'], $names($former));
        $this->assertSame('2026-11-30', $former['data'][0]['situation_date'], 'history kept and dated');
        $this->assertNull($former['data'][0]['next_action'], 'nothing to complete for someone who has left');
        $views = $in['summary']['views'];
        $this->assertSame(2, $views['arrivals']);
        $this->assertSame(2, $views['departures']);
        $this->assertSame(1, $views['former']);
        $this->assertSame(1 + 2 + 2, $in['summary']['active'] - ($views['in_post'] - 3), 'workforce = present + absent + departing, never former nor arrivals');
        $this->assertSame(count($this->people()['data']), array_sum($views), 'no view : every person (API compatibility)');
    }

    public function test_workforce_counts_and_global_search_follow_the_situation(): void
    {
        $this->fixtures();
        $c = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->getJson('/api/workforce/employees/summary')->assertOk()->json('situations');
        $this->assertSame(['arriving' => 2, 'active' => 1, 'absent' => 2, 'departing' => 2, 'former' => 1], array_intersect_key($c, array_flip(['arriving', 'active', 'absent', 'departing', 'former'])));
        $this->assertSame(5, $c['workforce']);
        $rows = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->getJson('/api/company/search?q=Sit')->assertOk()->json('groups.0.rows');
        $gone = collect($rows)->firstWhere('title', 'Gone Sit');
        $this->assertNotNull($gone, 'a former employee stays findable (history)');
        $this->assertMatchesRegularExpression('/Ancien collaborateur|Former employee/', (string) $gone['subtitle']);
        $this->assertSame('Gone Sit', end($rows)['title'], 'former staff after the others');
    }
}
