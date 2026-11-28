<?php

namespace Tests\Feature;

use App\Core\Alerts\PlatformAlert;
use App\Core\Documents\Services\DocumentVariableResolver;
use App\Core\Jobdomains\Jobdomain;
use App\Core\Workforce\CompensationPlan;
use App\Modules\Workforce\Conventions\CompanyRuleSources;
use App\Modules\Workforce\Conventions\ConventionAutomationStatus;
use App\Modules\Workforce\Conventions\ConventionSyncRun;
use App\Modules\Workforce\Conventions\ConventionWatch;
use App\Modules\Workforce\Conventions\JobdomainReadiness;
use App\Modules\Workforce\Conventions\ReferenceConfiguration;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * ADR-924 (lot 1 of audit 923) — regulatory truth : a validated legal rule, a rule to check and a software default are
 * never confused ; no overtime rate is assumed at contract creation ; « applied » means a control using an identified
 * validated rule ; « automatic » only while the watch is enabled, supervised and recently successful.
 */
class Adr924RegulatoryTruthTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 09:00:00');
        $this->presenceCompany();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function contract(?int $rate = null)
    {
        return app(CreateContractUseCase::class)->execute(employee: $this->presenceEmployee('O'.uniqid(), null, false), contractType: 'cdi', workModelKey: 'horaire',
            startDate: '2026-07-01', weeklyHours: 35.0, compensationType: 'hourly', hourlyRateCents: 1500, overtimeRateBps: $rate);
    }

    public function test_no_overtime_rate_is_assumed_when_creating_a_contract(): void
    {
        $plan = CompensationPlan::where('contract_id', $this->contract()->id)->firstOrFail();
        $this->assertSame('not_established', $plan->overtimeRateStatus());
        $this->assertNull($plan->establishedOvertimeRateBps());
        $this->assertNull($plan->overtime_rate);
        $this->assertSame(0, (int) $plan->overtime_rate_bps, 'never 2500 by default');
        $vars = (new \ReflectionMethod(DocumentVariableResolver::class, 'compensationFields'))->invoke(null, $plan);
        $this->assertSame('', $vars['compensation.overtime_rate_bps'], 'a document never prints a rate nobody set');
    }

    public function test_an_explicit_rate_is_kept_with_its_provenance(): void
    {
        $plan = CompensationPlan::where('contract_id', $this->contract(3000)->id)->firstOrFail();
        $this->assertSame('explicit', $plan->overtimeRateStatus());
        $this->assertSame(3000, $plan->establishedOvertimeRateBps());
    }

    public function test_existing_plans_are_preserved_as_legacy_and_never_rewritten(): void
    {
        $c = $this->contract();
        $legacy = CompensationPlan::create(['company_id' => $this->co->id, 'contract_id' => $c->id, 'compensation_type' => 'monthly', 'base_salary_cents' => 200000,
            'currency' => 'EUR', 'pay_frequency' => 'monthly', 'overtime_rate_bps' => 2500, 'effective_from' => '2025-01-01', 'effective_until' => '2026-06-30']);
        $this->assertSame('legacy', $legacy->overtimeRateStatus());
        $this->assertSame(2500, $legacy->establishedOvertimeRateBps(), 'kept as written');
        $this->assertSame(2500, (int) $legacy->fresh()->overtime_rate_bps);
    }

    public function test_the_api_refuses_an_implicit_zero_rate(): void
    {
        $e = $this->presenceEmployee('Api', null, false);
        $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => (string) $this->co->id])
            ->postJson("/api/workforce/employees/{$e->id}/contracts", ['contract_type' => 'cdi', 'work_model_key' => 'horaire', 'start_date' => '2026-07-01', 'weekly_hours' => 35, 'overtime_rate_bps' => 0])
            ->assertStatus(422)->assertJsonValidationErrors('overtime_rate_bps');
    }

    public function test_software_defaults_and_unvalidated_law_are_never_applied(): void
    {
        $ref = app(ReferenceConfiguration::class)->build(['company' => $this->co->fresh()]);
        $rows = collect($ref['groups'])->flatten(1);
        foreach ($rows->where('status', 'applied') as $r) {
            $this->assertNotSame('default', $r['source'], $r['key'].' : a software default is not an applied rule');
            $this->assertNotEmpty($r['controls'], $r['key'].' : applied requires a control');
        }
        $this->assertGreaterThan(0, $ref['summary']['software_default'], 'software defaults are counted apart');
        $this->assertSame($rows->where('source', 'default')->count(), $rows->where('status', 'software_default')->count() + $rows->where('source', 'default')->where('status', 'to_review')->count());
        $this->assertTrue($rows->where('source', 'law')->every(fn ($r) => $r['status'] !== 'applied'), 'no FR country rule is validated in the seed → none applied');
        $this->assertTrue($rows->filter(fn ($r) => str_starts_with($r['key'], 'notice_'))->every(fn ($r) => $r['status'] !== 'applied'), 'notice has no control');

        $sources = app(CompanyRuleSources::class)->list($this->co->fresh());
        $this->assertNotEmpty($sources['rules']);
        foreach ($sources['rules'] as $r) {
            $this->assertContains($r['legal_status'], ['validated', 'to_review', 'own', 'software_default']);
            if ($r['source'] === 'default') {
                $this->assertSame('software_default', $r['legal_status']);
            }
            if ($r['source'] === 'law') {
                $this->assertSame('to_review', $r['legal_status'], 'seeded country rules are not validated');
            }
        }
    }

    public function test_automatic_is_claimed_only_when_the_watch_is_enabled_supervised_and_recent(): void
    {
        $this->assertSame('disabled', ConventionAutomationStatus::for('FR')['state']);
        config(['conventions.watch.enabled' => true, 'conventions.sync.enabled' => true]);
        $this->assertSame('never_run', ConventionAutomationStatus::for('FR')['state']);

        $run = ConventionSyncRun::create(['source' => 'watch', 'market_key' => 'FR', 'status' => 'succeeded', 'started_at' => now()->subHours(3), 'finished_at' => now()->subHours(3)]);
        $s = ConventionAutomationStatus::for('FR');
        $this->assertSame('active', $s['state']);
        $this->assertTrue($s['automatic']);

        $run->forceFill(['finished_at' => now()->subHours(72), 'started_at' => now()->subHours(72)])->save();
        $this->assertSame('stale', ConventionAutomationStatus::for('FR')['state'], 'the recurring entry no longer runs');

        $run->forceFill(['finished_at' => now()->subHour()])->save();
        PlatformAlert::create(['fingerprint' => PlatformAlert::fingerprint('conventions', ConventionWatch::ALERT_TYPE, 'market', crc32('FR')), 'source' => 'conventions',
            'type' => ConventionWatch::ALERT_TYPE, 'severity' => 'critical', 'status' => 'active', 'title' => 'Convention watch failed (FR)', 'target_type' => 'market', 'target_id' => crc32('FR')]);
        $this->assertSame('failing', ConventionAutomationStatus::for('FR')['state'], 'an open failure alert = not automatic');

        config(['conventions.watch.enabled' => false]);
        $jd = Jobdomain::where('key', 'logistique')->firstOrFail();
        $r = app(JobdomainReadiness::class)->for($jd);
        $this->assertFalse($r['automation']['automatic']);
        $this->assertContains('watch_disabled', collect($r['exceptions'])->where('step', 'watch')->pluck('reason')->all());
    }

    public function test_the_company_is_told_when_its_convention_is_not_followed_automatically(): void
    {
        $this->actingAs($this->owner)->withHeaders(['X-Company-Id' => (string) $this->co->id])
            ->getJson('/api/workforce/convention-setup')->assertOk()->assertJsonPath('automatic', false);
    }
}
