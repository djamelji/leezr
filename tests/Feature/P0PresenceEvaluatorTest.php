<?php

namespace Tests\Feature;

use App\Core\Workforce\LeaveType;
use App\Modules\Workforce\Presence\PresenceEvaluator;
use App\Modules\Workforce\Presence\PresenceRules;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * P0 présence (P0-A) — the canonical presence reading : states along a 09:00–17:00 Paris shift, never « done » without a
 * punch, effective tolerance, late / early facts, approved absence, mode C, night across midnight, daylight saving, zone
 * of the place of work ; absences without counter no longer refused for lack of balance.
 */
class P0PresenceEvaluatorTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private function stateAt(int $employeeId, string $date, string $nowUtc): array
    {
        PresenceRules::flush();
        $day = PresenceEvaluator::day($this->co->id, $date, null, CarbonImmutable::parse($nowUtc, 'UTC'));

        return $day['employees'][$employeeId] ?? [];
    }

    public function test_states_along_a_shift_without_punch_never_say_done(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Karim');
        $this->presenceShift($e, '2026-11-24', '09:00', '17:00'); // Paris = UTC+1 : 08:00 → 16:00 UTC

        $this->assertSame('expected', $this->stateAt($e->id, '2026-11-24', '2026-11-24 07:30:00')['state']);
        $this->assertSame('awaiting_arrival', $this->stateAt($e->id, '2026-11-24', '2026-11-24 08:01:00')['state'], 'started, within the 15 min tolerance');
        $this->assertSame('awaiting_arrival', $this->stateAt($e->id, '2026-11-24', '2026-11-24 08:14:00')['state']);
        $late = $this->stateAt($e->id, '2026-11-24', '2026-11-24 08:30:00');
        $this->assertSame('not_arrived', $late['state']);
        $this->assertSame([['not_arrived', 30]], array_map(fn ($f) => [$f['type'], $f['minutes']], $late['facts']));
        $after = $this->stateAt($e->id, '2026-11-24', '2026-11-24 16:30:00');
        $this->assertSame('presumed_absence', $after['state'], 'ended without any punch : presumed absence, never done');
        $this->assertSame('presumed_absence', $after['facts'][0]['type']);
        $this->assertTrue($after['facts'][0]['blocks_timesheet']);
        $this->assertSame($late['facts'][0]['key'], $after['facts'][0]['key'], 'one incident whose nature evolves (same dedup key)');
        $this->assertSame('presumed_absence', $this->stateAt($e->id, '2026-11-24', '2026-11-25 09:00:00')['state'], 'still to qualify the next day');
    }

    public function test_late_arrival_early_departure_and_forgotten_clock_out(): void
    {
        $this->presenceCompany();
        $nadia = $this->presenceEmployee('Nadia');
        $this->presenceShift($nadia, '2026-11-24', '09:00', '17:00');
        $this->presencePunch($nadia, '2026-11-24', '2026-11-24 09:20:00', '2026-11-24 16:05:00'); // 10:20 → 17:05 Paris
        $n = $this->stateAt($nadia->id, '2026-11-24', '2026-11-24 17:00:00');
        $this->assertSame('completed', $n['state']);
        $this->assertSame([['late_arrival', 80]], array_map(fn ($f) => [$f['type'], $f['minutes']], $n['facts']), '80 min late, no early departure (17:05)');
        $this->assertTrue($n['facts'][0]['blocks_timesheet'], 'PAY-FIX-B6 : a late arrival blocks the approval until qualified (GA-03) — and says so');

        $thomas = $this->presenceEmployee('Thomas');
        $this->presenceShift($thomas, '2026-11-24', '09:00', '17:00');
        $this->presencePunch($thomas, '2026-11-24', '2026-11-24 08:00:00', '2026-11-24 14:00:00'); // 09:00 → 15:00 Paris
        $t = $this->stateAt($thomas->id, '2026-11-24', '2026-11-24 17:00:00');
        $this->assertSame([['early_departure', 120]], array_map(fn ($f) => [$f['type'], $f['minutes']], $t['facts']));

        $bob = $this->presenceEmployee('Bob');
        $this->presenceShift($bob, '2026-11-24', '09:00', '17:00');
        $this->presencePunch($bob, '2026-11-24', '2026-11-24 08:02:00');
        $this->assertSame('present', $this->stateAt($bob->id, '2026-11-24', '2026-11-24 12:00:00')['state']);
        $b = $this->stateAt($bob->id, '2026-11-24', '2026-11-24 18:30:00'); // end 16:00 UTC + 120 min
        $this->assertSame('open_punch', $b['state']);
        $this->assertSame('missing_clock_out', $b['facts'][0]['type']);
    }

    public function test_tolerance_is_the_effective_policy_not_a_constant(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Lea');
        $this->presenceShift($e, '2026-11-24', '09:00', '17:00');
        \App\Core\Policies\CompanyPolicy::create(['company_id' => $this->co->id, 'domain' => 'workforce', 'policy_key' => 'arrival_tolerance_minutes', 'value' => 5, 'effective_from' => '2026-01-01', 'source' => 'manual']);
        $s = $this->stateAt($e->id, '2026-11-24', '2026-11-24 08:06:00');
        $this->assertSame('not_arrived', $s['state'], 'company rule of 5 min applies');
        $this->assertSame(5, $s['rules']['arrival_tolerance_minutes']);
        $this->assertSame('company_rule', $s['rules']['origin']['arrival_tolerance_minutes']);
    }

    public function test_approved_absence_mode_c_and_no_contract_expectations(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Paul');
        $this->presenceShift($e, '2026-11-24', '09:00', '17:00');
        $sick = LeaveType::withoutCompanyScope()->create(['company_id' => $this->co->id, 'code' => 'sick_leave', 'name' => 'Congé maladie', 'accrual_mode' => 'none', 'is_paid' => true, 'requires_approval' => true, 'enabled' => true]);
        // P0-A : a type without accrual is recorded without balance (it was refused « Available: 0 »)
        $leave = app(\App\Modules\Workforce\UseCases\RequestLeaveUseCase::class)->execute(employee: $e, leaveTypeId: $sick->id, dateFrom: '2026-11-24', dateTo: '2026-11-24', daysCountHundredths: 100);
        app(\App\Modules\Workforce\UseCases\ApproveLeaveRequestUseCase::class)->execute(request: $leave->fresh(), reviewerId: $this->owner->id);
        $s = $this->stateAt($e->id, '2026-11-24', '2026-11-24 16:30:00');
        $this->assertSame('on_leave', $s['state']);
        $this->assertSame([], $s['facts']);

        // a counter-consuming type still checks the balance (message in French)
        $cp = LeaveType::withoutCompanyScope()->create(['company_id' => $this->co->id, 'code' => 'annual_leave', 'name' => 'Congés payés', 'accrual_mode' => 'monthly', 'is_paid' => true, 'requires_approval' => true, 'enabled' => true]);
        $other = $this->presenceEmployee('Ines');
        app()->setLocale('fr');
        try {
            app(\App\Modules\Workforce\UseCases\RequestLeaveUseCase::class)->execute(employee: $other, leaveTypeId: $cp->id, dateFrom: '2026-11-26', dateTo: '2026-11-26', daysCountHundredths: 100);
            $this->fail('balance must be checked for paid leave');
        } catch (\DomainException $ex) {
            $this->assertStringContainsString('Solde insuffisant', $ex->getMessage());
        }

        // mode C (no punch) : no punch is ever an anomaly
        $mechanism = \App\Modules\Workforce\Time\Policies\TimePolicyResolver::marketRules('FR', '2026-11-24')['mode_c_substitutes'][0] ?? null;
        $this->assertNotNull($mechanism, 'the FR market documents a substitute mechanism for mode C');
        $c = $this->presenceEmployee('Chef');
        $this->presenceShift($c, '2026-11-24', '09:00', '17:00');
        $policy = \App\Core\Workforce\TimePolicy::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'name' => 'Cadres', 'mode' => 'C', 'substitution' => $mechanism, 'is_default' => false, 'channels' => ['web'], 'geolocation' => 'off', 'validation' => 'manager', 'half_day_allowed' => true, 'geo_radius_m' => 200, 'lock_version' => 0]);
        \App\Core\Workforce\TimePolicyAssignment::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'scope' => 'employee', 'scope_id' => $c->id, 'policy_id' => $policy->id, 'effective_from' => '2026-01-01']);
        $cs = $this->stateAt($c->id, '2026-11-24', '2026-11-24 16:30:00');
        $this->assertSame('C', $cs['mode']);
        $this->assertSame('no_obligation', $cs['state']);
        $this->assertSame([], $cs['facts']);
    }

    public function test_night_across_midnight_and_daylight_saving(): void
    {
        $this->presenceCompany();
        $n = $this->presenceEmployee('Nuit');
        // 2026-10-25 : Paris goes back from 03:00 CEST to 02:00 CET — a 22:00 → 06:00 night lasts 9 h
        $this->presenceShift($n, '2026-10-24', '22:00', '06:00', 'Europe/Paris', '2026-10-25');
        $this->presencePunch($n, '2026-10-24', '2026-10-24 20:00:00', '2026-10-25 05:00:00'); // 22:00 CEST → 06:00 CET
        $s = $this->stateAt($n->id, '2026-10-24', '2026-10-25 06:00:00');
        $this->assertSame('completed', $s['state']);
        $this->assertSame([], $s['facts'], 'on time, full night : no lateness, no early departure');
        $this->assertSame('2026-10-24T20:00:00+00:00', $s['shifts'][0]['start_at']);
        $this->assertSame('2026-10-25T05:00:00+00:00', $s['shifts'][0]['end_at']);

        $m = $this->presenceEmployee('Absent');
        $this->presenceShift($m, '2026-10-24', '22:00', '06:00', 'Europe/Paris', '2026-10-25');
        $this->assertSame('not_arrived', $this->stateAt($m->id, '2026-10-24', '2026-10-24 23:59:00')['state'], 'after midnight UTC, still the night of the 24th');
        $this->assertSame('presumed_absence', $this->stateAt($m->id, '2026-10-24', '2026-10-25 05:01:00')['state']);
    }

    public function test_site_zone_and_api_serves_wall_times_with_zone(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Yassine');
        // a site in New York (UTC−5) of a French company : its 09:00 is 14:00 UTC, whatever the company or browser zone
        $this->presenceShift($e, '2026-11-24', '09:00', '17:00', 'America/New_York');
        $this->presencePunch($e, '2026-11-24', '2026-11-24 14:05:00', '2026-11-24 22:00:00');
        $s = $this->stateAt($e->id, '2026-11-24', '2026-11-24 22:30:00');
        $this->assertSame('completed', $s['state']);
        $this->assertSame([], $s['facts'], '09:05 New York is within tolerance — not 6 h 05 late as in Paris time');

        Carbon::setTestNow('2026-11-24 22:30:00');
        $board = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->getJson('/api/workforce/time-entries/cockpit/board?date=2026-11-24')->assertOk()->json();
        $row = collect($board['data'] ?? $board)->firstWhere('employee_id', $e->id);
        $this->assertSame('2026-11-24T09:00:00', $row['planned_start'], 'wall clock, no offset : the browser does not convert it');
        $this->assertSame('America/New_York', $row['timezone']);
        $this->assertSame('completed', $row['presence_state']);
        Carbon::setTestNow();
    }

    public function test_split_shift_two_periods_presence_despite_leave_mode_b_and_changed_shift(): void
    {
        $this->presenceCompany();
        // split shift 09–12 / 14–18 with two punched periods : no incident
        $a = $this->presenceEmployee('Coupe');
        $this->presenceShift($a, '2026-11-24', '09:00', '12:00');
        $this->presenceShift($a, '2026-11-24', '14:00', '18:00');
        $this->presencePunch($a, '2026-11-24', '2026-11-24 07:58:00', '2026-11-24 11:01:00');
        $this->presencePunch($a, '2026-11-24', '2026-11-24 12:59:00', '2026-11-24 17:00:00');
        $s = $this->stateAt($a->id, '2026-11-24', '2026-11-24 17:30:00');
        $this->assertSame(['completed', 'completed'], array_column($s['shifts'], 'state'));
        $this->assertSame([], $s['facts']);
        // one punch covering both parts : no false « not arrived » on the afternoon
        $b = $this->presenceEmployee('Continu');
        $this->presenceShift($b, '2026-11-24', '09:00', '12:00');
        $this->presenceShift($b, '2026-11-24', '14:00', '18:00');
        $this->presencePunch($b, '2026-11-24', '2026-11-24 08:00:00', '2026-11-24 17:00:00');
        $this->assertSame([], $this->stateAt($b->id, '2026-11-24', '2026-11-24 17:30:00')['facts']);
        // afternoon missed : only that part is a presumed absence
        $c = $this->presenceEmployee('Matin');
        $sc1 = $this->presenceShift($c, '2026-11-24', '09:00', '12:00');
        $sc2 = $this->presenceShift($c, '2026-11-24', '14:00', '18:00');
        $this->presencePunch($c, '2026-11-24', '2026-11-24 08:00:00', '2026-11-24 11:00:00');
        $f = $this->stateAt($c->id, '2026-11-24', '2026-11-24 17:30:00')['facts'];
        $this->assertSame([['presumed_absence', $sc2->id]], array_map(fn ($x) => [$x['type'], $x['shift_id']], $f));

        // presence during an approved absence
        $d = $this->presenceEmployee('Conge');
        $this->presenceShift($d, '2026-11-24', '09:00', '17:00');
        $unpaid = \App\Core\Workforce\LeaveType::withoutCompanyScope()->create(['company_id' => $this->co->id, 'code' => 'unpaid', 'name' => 'Sans solde', 'accrual_mode' => 'none', 'is_paid' => false, 'requires_approval' => true, 'enabled' => true]);
        $l = app(\App\Modules\Workforce\UseCases\RequestLeaveUseCase::class)->execute(employee: $d, leaveTypeId: $unpaid->id, dateFrom: '2026-11-24', dateTo: '2026-11-24', daysCountHundredths: 100);
        app(\App\Modules\Workforce\UseCases\ApproveLeaveRequestUseCase::class)->execute(request: $l->fresh(), reviewerId: $this->owner->id);
        $this->presencePunch($d, '2026-11-24', '2026-11-24 08:00:00', '2026-11-24 16:00:00');
        $fd = $this->stateAt($d->id, '2026-11-24', '2026-11-24 17:30:00')['facts'];
        $this->assertSame(['leave_presence_conflict'], array_column($fd, 'type'));
        $this->assertTrue($fd[0]['blocks_timesheet']);

        // mode B (daily declaration) : not subject to punching, no fact
        $e = $this->presenceEmployee('Jour');
        $this->presenceShift($e, '2026-11-24', '09:00', '17:00');
        $policy = \App\Core\Workforce\TimePolicy::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'name' => 'Journée', 'mode' => 'B', 'is_default' => false, 'channels' => ['web'], 'geolocation' => 'off', 'validation' => 'manager', 'half_day_allowed' => true, 'geo_radius_m' => 200, 'lock_version' => 0]);
        \App\Core\Workforce\TimePolicyAssignment::withoutGlobalScopes()->create(['company_id' => $this->co->id, 'scope' => 'employee', 'scope_id' => $e->id, 'policy_id' => $policy->id, 'effective_from' => '2026-01-01']);
        $se = $this->stateAt($e->id, '2026-11-24', '2026-11-24 17:30:00');
        $this->assertSame(['B', 'no_obligation', []], [$se['mode'], $se['state'], $se['facts']]);
    }
}
