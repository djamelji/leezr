<?php

namespace Tests\Feature;

use App\Core\Workforce\Shift;
use App\Modules\Workforce\Presence\PresenceIncident;
use App\Modules\Workforce\Presence\PresenceIncidentDetector;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * P0 présence (P0-B) — the incident engine : persisted facts, idempotent runs, concurrent runs, catch-up after an
 * interruption, re-evaluation on business events, decisions never overridden, notifications at most once, tenants
 * isolated, nothing before the activation day.
 */
class P0PresenceIncidentEngineTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    private function run_(string $nowUtc, ?string $since = null): ?array
    {
        Carbon::setTestNow($nowUtc);

        return app(PresenceIncidentDetector::class)->runCompany($this->co, CarbonImmutable::parse($nowUtc, 'UTC'), true, $since);
    }

    private function incidents(): \Illuminate\Support\Collection
    {
        return PresenceIncident::withoutGlobalScopes()->where('company_id', $this->co->id)->orderBy('id')->get();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_lifecycle_of_an_absence_without_punch_idempotent_and_notified_once(): void
    {
        $this->presenceCompany();
        $mgrUser = \App\Core\Models\User::factory()->create();
        $teamRole = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->co->id, 'key' => 'team', 'name' => 'Chef']);
        $teamRole->syncPermissionsSafe(\App\Company\RBAC\CompanyPermission::whereIn('key', ['workforce.view', 'workforce.timesheet_approve_team'])->pluck('id')->all());
        $this->co->memberships()->create(['user_id' => $mgrUser->id, 'role' => 'user', 'company_role_id' => $teamRole->id]);
        $boss = $this->presenceEmployee('Chef', null, true, $mgrUser);
        $salUser = \App\Core\Models\User::factory()->create();
        $this->co->memberships()->create(['user_id' => $salUser->id, 'role' => 'user', 'company_role_id' => \Tests\Support\TestRoles::withoutPermissions($this->co)]);
        $sal = $this->presenceEmployee('Sal', $boss->id, true, $salUser);
        $this->presenceShift($sal, '2026-11-24', '09:00', '17:00'); // 08:00 → 16:00 UTC

        $this->assertSame(0, $this->run_('2026-11-24 07:55:00', '2026-11-24')['created'], 'before the shift : nothing');
        $this->assertSame(0, $this->run_('2026-11-24 08:10:00')['created'], 'within tolerance : nothing');
        $r = $this->run_('2026-11-24 08:16:00');
        $this->assertSame(1, $r['created']);
        $i = $this->incidents()->sole();
        $this->assertSame(['not_arrived', 'detected'], [$i->type, $i->status]);
        $this->assertSame(15, $i->policy_snapshot['arrival_tolerance_minutes']);
        $this->assertNotNull($i->employee_reminded_at, 'the employee is reminded after 15 min');
        $this->assertNull($i->manager_alerted_at, 'the manager is alerted after 30 min only');

        $again = $this->run_('2026-11-24 08:16:30');
        $this->assertSame([0, 0], [$again['created'], $again['notified']], 'a second run changes nothing');
        $this->run_('2026-11-24 08:31:00');
        $this->assertNotNull($this->incidents()->sole()->manager_alerted_at);
        $sent = fn ($u, string $topic) => \App\Core\Notifications\NotificationEvent::where('recipient_id', $u->id)->where('topic_key', $topic)->count();
        $this->assertSame(1, $sent($salUser, 'workforce.presence_reminder'), 'reminder once');
        $this->assertSame(1, $sent($mgrUser, 'workforce.presence_incident'), 'the DIRECT manager is alerted, once');
        $this->assertSame(0, $sent($this->owner, 'workforce.presence_incident'), 'not everyone');

        $this->run_('2026-11-24 16:05:00');
        $i = $this->incidents()->sole();
        $this->assertSame(['presumed_absence', 'detected', true], [$i->type, $i->status, $i->blocks_timesheet], 'same incident, nature evolved');
        $this->assertNotNull($i->escalated_at, 'nobody acted after 120 min : escalated');
        $events = $i->events()->pluck('event')->all();
        $this->assertSame(['detected', 'employee_reminded', 'manager_alerted', 'nature_changed', 'absence_alerted', 'escalated'], array_values(array_filter($events, fn ($e) => $e !== 'shift_changed')));
        $this->assertSame(1, $this->incidents()->count(), 'never a duplicate');
        // a direct manager WITHOUT any right to decide is never the ONLY one alerted (found by the browser recipe) ; since the
        // finalisation (ADR-908) he is still INFORMED, next to the people who can decide
        $teamRole->syncPermissionsSafe(\App\Company\RBAC\CompanyPermission::whereIn('key', ['workforce.view'])->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$this->owner->id, $mgrUser->id], app(\App\Modules\Workforce\Presence\PresenceNotifier::class)->managers($this->co, $sal->fresh())->pluck('id')->all());
        $this->assertSame(2, $sent($mgrUser, 'workforce.presence_incident'), 'then told it became a presumed absence');
        $this->assertSame(1, $sent($this->owner, 'workforce.presence_escalated'), 'escalated to who sees everyone\'s time');
        $this->assertSame(1, $sent($salUser, 'workforce.presence_reminder'));
    }

    public function test_reevaluation_on_punch_absence_and_shift_change_keeps_decisions(): void
    {
        $this->presenceCompany();
        $a = $this->presenceEmployee('Ana');
        $b = $this->presenceEmployee('Bea');
        $c = $this->presenceEmployee('Cid');
        $sa = $this->presenceShift($a, '2026-11-24', '09:00', '17:00');
        $sb = $this->presenceShift($b, '2026-11-24', '09:00', '17:00');
        $sc = $this->presenceShift($c, '2026-11-24', '09:00', '17:00');
        $this->run_('2026-11-24 09:00:00', '2026-11-24');
        $this->assertSame(3, $this->incidents()->count());

        // Ana's punch is recorded after the fact by her manager (09:00 Paris) : the untouched incident closes itself
        $this->presencePunch($a, '2026-11-24', '2026-11-24 08:00:00');
        $ia = $this->incidents()->firstWhere('employee_id', $a->id);
        $this->assertSame(['regularised', 'regularised_by_punch', false], [$ia->status, $ia->qualification, $ia->fact_active], 're-evaluated on the punch event');

        // Bea : her absence is approved → justified, linked to the leave
        $sick = \App\Core\Workforce\LeaveType::withoutCompanyScope()->create(['company_id' => $this->co->id, 'code' => 'sick_leave', 'name' => 'Maladie', 'accrual_mode' => 'none', 'is_paid' => true, 'requires_approval' => true, 'enabled' => true]);
        $leave = app(\App\Modules\Workforce\UseCases\RequestLeaveUseCase::class)->execute(employee: $b, leaveTypeId: $sick->id, dateFrom: '2026-11-24', dateTo: '2026-11-24', daysCountHundredths: 100);
        app(\App\Modules\Workforce\UseCases\ApproveLeaveRequestUseCase::class)->execute(request: $leave->fresh(), reviewerId: $this->owner->id);
        $ib = $this->incidents()->firstWhere('employee_id', $b->id);
        $this->assertSame(['regularised', 'justified_absence', $leave->id], [$ib->status, $ib->qualification, $ib->leave_request_id]);

        // Cid : a manager DECIDED (unjustified) ; then the shift is cancelled → the decision stays, an event says why
        $ic = $this->incidents()->firstWhere('employee_id', $c->id);
        $ic->forceFill(['status' => 'confirmed', 'qualification' => 'unjustified_absence', 'decided_at' => now(), 'decided_by_user_id' => $this->owner->id, 'decision_reason' => 'Aucune nouvelle'])->save();
        Shift::withoutGlobalScopes()->find($sc->id)->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();
        $ic = $ic->fresh();
        $this->assertSame(['confirmed', 'unjustified_absence', false], [$ic->status, $ic->qualification, $ic->fact_active]);
        $this->assertContains('fact_withdrawn', $ic->events()->pluck('event')->all());
    }

    public function test_concurrent_runs_catch_up_activation_day_and_tenant_isolation(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Julie');
        $this->presenceShift($e, '2026-11-20', '09:00', '17:00'); // before activation : never reinterpreted
        $this->presenceShift($e, '2026-11-23', '09:00', '17:00');
        $this->presenceShift($e, '2026-11-24', '09:00', '17:00');
        $first = $this->co;

        // a concurrent run holding the lock : skipped, nothing written twice
        $lock = Cache::lock("presence-detect:{$first->id}", 300);
        $lock->get();
        $this->assertNull($this->run_('2026-11-23 17:00:00', '2026-11-23'));
        $lock->release();

        $this->run_('2026-11-23 17:00:00', '2026-11-23');
        $this->assertSame(['2026-11-23'], $this->incidents()->map(fn ($i) => $i->local_date->toDateString())->all());
        // the worker stops for a day ; the next run catches up from the last day done
        $r = $this->run_('2026-11-25 07:00:00');
        $this->assertSame(['2026-11-23', '2026-11-24', '2026-11-25'], $r['days']);
        $this->assertSame(['2026-11-23', '2026-11-24'], $this->incidents()->map(fn ($i) => $i->local_date->toDateString())->all(), 'the 20th (before activation) is never reinterpreted');

        // another company : its incidents are its own
        $this->presenceCompany();
        $other = $this->presenceEmployee('Autre');
        $this->presenceShift($other, '2026-11-24', '09:00', '17:00');
        $this->run_('2026-11-24 17:00:00', '2026-11-24');
        $this->assertSame([$other->id], $this->incidents()->pluck('employee_id')->all());
        $this->assertSame(2, PresenceIncident::withoutGlobalScopes()->where('company_id', $first->id)->count());

        // the simulation of history writes nothing
        $before = PresenceIncident::withoutGlobalScopes()->count();
        $this->artisan('workforce:simulate-presence-history', ['--company' => $first->id, '--from' => '2026-11-18', '--to' => '2026-11-22'])->assertSuccessful();
        $this->assertSame($before, PresenceIncident::withoutGlobalScopes()->count());
    }

    public function test_policy_rules_are_editable_and_the_recipe_clock_is_refused_outside_a_clone(): void
    {
        $this->presenceCompany();
        $resp = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->postJson('/api/workforce/time-policies', [
            'name' => 'Quai', 'mode' => 'A', 'presence_rules' => ['arrival_tolerance_minutes' => 5, 'manager_alert_after_minutes' => 10, 'employee_reminder_enabled' => false],
        ])->assertCreated()->json('policy');
        $this->assertSame(['arrival_tolerance_minutes' => 5, 'manager_alert_after_minutes' => 10, 'employee_reminder_enabled' => false], $resp['presence_rules']);
        $e = $this->presenceEmployee('Lea');
        // the first policy of the company is its default : its rules apply key by key, the rest is inherited
        $eff = $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => $this->co->id])->getJson("/api/workforce/employees/{$e->id}/time-policy")->assertOk()->json('presence');
        $this->assertSame([5, 10, false, 120], [$eff['arrival_tolerance_minutes'], $eff['manager_alert_after_minutes'], $eff['employee_reminder_enabled'], $eff['escalation_after_minutes']]);
        $this->assertSame(['company', 'default'], [$eff['origin']['arrival_tolerance_minutes'], $eff['origin']['escalation_after_minutes']]);

        putenv('RECIPE_CLOCK_FILE='.($f = tempnam(sys_get_temp_dir(), 'clk')));
        file_put_contents($f, '2030-01-01 00:00:00');
        $this->assertNull(\App\Core\System\RecipeClock::apply(), 'testing env / non-clone database : never applied');
        putenv('RECIPE_CLOCK_FILE');
        @unlink($f);
        // a simulated clock never writes into the machine's shared file cache (it would date limiter counters for everyone)
        config(['cache.default' => 'file']);
        $this->assertFalse(\App\Core\System\RecipeClock::cacheIsIsolated());
        config(['cache.default' => 'database']);
        $this->assertTrue(\App\Core\System\RecipeClock::cacheIsIsolated());
    }

    public function test_a_changed_shift_is_followed_and_a_replaced_shift_keeps_the_holder_incident(): void
    {
        $this->presenceCompany();
        $e = $this->presenceEmployee('Modif');
        $r = $this->presenceEmployee('Remplacant');
        $s = $this->presenceShift($e, '2026-11-24', '09:00', '17:00');
        $this->run_('2026-11-24 08:30:00', '2026-11-24');
        $i = $this->incidents()->sole();
        // the shift moves to 10:00 : the incident follows (same incident, times updated, event)
        Shift::withoutGlobalScopes()->find($s->id)->forceFill(['start_at' => '2026-11-24 10:00:00'])->save();
        $this->run_('2026-11-24 09:30:00');
        $i = $i->fresh();
        $this->assertSame('2026-11-24 10:00:00', $i->expected_start->format('Y-m-d H:i:s'));
        $this->assertContains('shift_changed', $i->events()->pluck('event')->all());
        // replaced (no-show) : the replacement covers the post, the holder's absence still has to be qualified
        app(\App\Modules\Workforce\UseCases\CreateReplacementShiftUseCase::class)->execute(companyId: $this->co->id, originalShiftId: $s->id, replacementEmployeeId: $r->id, startAt: '2026-11-24 10:00:00', endAt: '2026-11-24 17:00:00');
        $this->run_('2026-11-24 16:30:00');
        $i = $i->fresh();
        $this->assertSame(['presumed_absence', 'detected', true], [$i->type, $i->status, $i->fact_active]);
    }
}
