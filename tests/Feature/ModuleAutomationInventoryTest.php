<?php

namespace Tests\Feature;

use App\Core\Models\Company;
use App\Core\Modules\CompanyModuleActivationReason;
use App\Core\Modules\ModuleAutomationGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\BuildsPresenceCompany;
use Tests\TestCase;

/**
 * Cadrage F, P0 — every scheduled task is CLASSIFIED : a business automation of a company module is guarded (it produces
 * nothing for a company whose module is inactive) ; finalisation of engaged operations, security, retention and platform /
 * core tasks are deliberately not blocked. A new scheduled task fails this test until it is classified here.
 */
class ModuleAutomationInventoryTest extends TestCase
{
    use BuildsPresenceCompany, RefreshDatabase;

    /** business => the file holding the module guard (ModuleAutomationGuard / ModuleGate / AiToolRegistry) */
    private const BUSINESS = [
        'workforce:discipline-automation' => 'app/Modules/Workforce/Discipline/DisciplineFactRegistry.php', // via DisciplineAutomation::enabled()
        'workforce:sweep-absence-justifications' => 'app/Console/Commands/WorkforceSweepAbsenceJustificationsCommand.php',
        'workforce:escalate-requests' => 'app/Modules/Workforce/Requests/RequestEscalationService.php',
        'leave:accrue' => 'app/Console/Commands/AccrueLeaveCommand.php',
        'workforce:detect-presence-incidents' => 'app/Modules/Workforce/Presence/PresenceIncidentDetector.php',
        'assistant:run-orders' => 'app/Modules/Core/Assistant/AiToolRegistry.php',
    ];

    /** not blocked on purpose — finishing what was engaged, protecting, keeping the law */
    private const NOT_BLOCKED = [
        'finalisation' => ['company-exports:reconcile', 'workforce:apply-departures', 'workforce:apply-amendments', 'leave:consume-due', 'workforce:signature-expire', 'workforce:flush-planning-notifications',
            'dsn:poll-pending'], // M-D.2 : an answer to a declaration already filed is followed even when the module is archived
        'security' => ['onboarding:expire', 'onboarding:scan-uploads', 'members:invitations-expire'],
        'retention' => ['workforce:purge-time-positions', 'referrals:purge', 'onboarding:retention', 'company-exports:prune', 'devices:prune'],
        'platform_or_core' => ['modules:record-states', 'modules:execute-due', 'scheduler:heartbeat', 'access:announce-expired', 'markets:social-model-sync', 'live:dispatch-pending', 'fx:rates-sync', 'billing:renew', 'billing:seat-recount', 'billing:process-dunning',
            'billing:reconcile', 'storage:reconcile', 'storage:reservations-recover', 'billing:refunds-resume', 'billing:recover-webhooks', 'billing:recover-checkouts',
            'billing:reconcile-spend-intents', 'billing:check-dlq', 'billing:check-expiring-cards', 'billing:check-trial-expiring', 'billing:send-reminders',
            'billing:expire-trials', 'billing:collect-scheduled', 'documents:check-expiration', 'documents:auto-renew', 'documents:auto-remind',
            'workflow:reset-daily-counters', 'alerts:evaluate', 'alerts:escalate', 'usage:collect-snapshots', 'email:fetch-inbox', 'registration:detect-abandoned',
            'integrations:deliver-webhooks', 'devices:evaluate-presence', 'cockpit:refresh', 'company-closures:run'],
    ];

    public function test_every_scheduled_task_is_classified_and_every_business_one_is_guarded(): void
    {
        preg_match_all("/Schedule::command\\('([a-z0-9:-]+)/", file_get_contents(base_path('routes/console.php')), $m);
        $scheduled = array_values(array_unique($m[1]));
        $this->assertNotEmpty($scheduled);
        $classified = array_merge(array_keys(self::BUSINESS), ...array_values(self::NOT_BLOCKED));
        $this->assertSame([], array_values(array_diff($scheduled, $classified)), 'unclassified scheduled task(s) : add them to the inventory');
        $this->assertSame([], array_values(array_diff($classified, $scheduled)), 'inventory entry no longer scheduled : remove it');

        $commands = Artisan::all();
        foreach (self::BUSINESS as $name => $file) {
            $this->assertArrayHasKey($name, $commands);
            $this->assertMatchesRegularExpression('/ModuleAutomationGuard::|ModuleGate::isActive/', file_get_contents(base_path($file)), "$name is not guarded");
        }
    }

    public function test_the_guard_reads_the_activation_reasons_at_each_call_never_a_cached_answer(): void
    {
        $co = $this->presenceCompany();
        $this->assertTrue(ModuleAutomationGuard::allows($co, 'workforce'));
        $this->assertSame([$co->id], ModuleAutomationGuard::filterCompanyIds('workforce', [$co->id, 999999]));

        CompanyModuleActivationReason::where('company_id', $co->id)->where('module_key', 'workforce')->delete();
        $this->assertFalse(ModuleAutomationGuard::allows($co->id, 'workforce'), 'a long-lived worker sees the deactivation at once');
        $this->assertFalse(ModuleAutomationGuard::allows(999999, 'workforce'));
        $this->assertTrue(Company::whereKey($co->id)->exists(), 'nothing deleted');
    }

    // ADR-965.1 — a TRUE resumption only : another reason keeping the module active is not a pause ; successive
    // reactivations move the date, never duplicate the row
    public function test_the_guard_records_a_pause_and_a_true_resumption_only(): void
    {
        $co = $this->presenceCompany();
        \Illuminate\Support\Carbon::setTestNow('2026-12-01 08:00:00');
        CompanyModuleActivationReason::create(['company_id' => $co->id, 'module_key' => 'workforce', 'reason' => CompanyModuleActivationReason::REASON_PLAN]);
        CompanyModuleActivationReason::where('company_id', $co->id)->where('module_key', 'workforce')->where('reason', '!=', CompanyModuleActivationReason::REASON_PLAN)->delete();
        $this->assertTrue(ModuleAutomationGuard::allows($co, 'workforce'), 'still active through the other reason');
        $this->assertNull(ModuleAutomationGuard::resumedAt($co, 'workforce'));
        $this->assertFalse(\DB::table('module_automation_states')->where('company_id', $co->id)->where('module_key', 'workforce')->exists(), 'never paused : no row');

        $reasons = CompanyModuleActivationReason::where('company_id', $co->id)->where('module_key', 'workforce')->get();
        CompanyModuleActivationReason::where('company_id', $co->id)->where('module_key', 'workforce')->delete();
        $this->assertFalse(ModuleAutomationGuard::allows($co, 'workforce'));
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 08:00:00');
        $this->assertFalse(ModuleAutomationGuard::allows($co, 'workforce'));
        $this->assertSame('2026-12-01 08:00:00', \DB::table('module_automation_states')->where('company_id', $co->id)->where('module_key', 'workforce')->value('paused_since'), 'the pause keeps its true date');
        $this->assertNull(ModuleAutomationGuard::resumedAt($co, 'workforce'), 'paused : no resumption');

        // ADR-965.2 — the reactivation is DATED when it happens (central recorder on the activation reasons), not when an
        // automation happens to look : an automation running days later still sees the true date
        $reasons->each(fn ($r) => CompanyModuleActivationReason::create($r->only(['company_id', 'module_key', 'reason', 'source_module_key'])));
        \Illuminate\Support\Carbon::setTestNow('2026-12-05 08:00:00');
        $this->assertTrue(ModuleAutomationGuard::allows($co, 'workforce'));
        $this->assertSame('2026-12-02 08:00:00', ModuleAutomationGuard::resumedAt($co, 'workforce')?->format('Y-m-d H:i:s'), 'the true transition date');
        $this->assertSame(1, \DB::table('module_automation_states')->where('company_id', $co->id)->where('module_key', 'workforce')->count(), 'one row, never duplicated');
        \Illuminate\Support\Carbon::setTestNow();
    }

    // ADR-965.1 (D) — months not accrued while the leave module was off are never credited automatically : HR is told
    // once per gap, the run is not a failure
    public function test_an_accrual_gap_is_told_to_hr_once_never_credited_and_never_blocks_the_current_month(): void
    {
        $co = $this->presenceCompany();
        \App\Core\Jobdomains\Jobdomain::where('key', 'logistique')->update(['default_modules' => ['workforce', 'workforce_planning', 'workforce_leave']]);
        CompanyModuleActivationReason::create(['company_id' => $co->id, 'module_key' => 'workforce_leave', 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
        \Illuminate\Support\Carbon::setTestNow('2026-11-15 10:00:00');
        \App\Core\Workforce\LeaveType::query()->create(['company_id' => $co->id, 'code' => 'CP', 'name' => 'Congés payés', 'accrual_mode' => 'monthly',
            'annual_entitlement_hundredths' => 2500, 'enabled' => true, 'is_paid' => true]);
        $e = $this->presenceEmployee('Gap');
        $hr = \App\Core\Models\User::factory()->create();
        $co->memberships()->create(['user_id' => $hr->id, 'role' => 'owner']);
        $this->artisan('leave:accrue', ['--company' => $co->id, '--period' => '2026-08'])->assertSuccessful();

        foreach (['2026-10', '2026-10'] as $p) { // September never accrued (module off) : a gap
            $this->artisan('leave:accrue', ['--company' => $co->id, '--period' => $p])->assertSuccessful();
        }
        // ADR-965.3 — the missing month is noted « to regularise », never credited ; the current month is accrued as usual
        $this->assertSame(['2026-08', '2026-10'], \App\Core\Workforce\LeaveLedgerEntry::where('employee_id', $e->id)->pluck('period_key')->unique()->sort()->values()->all(), 'September never credited automatically');
        $this->assertSame(['2026-09' => 'pending'], \DB::table('leave_accrual_regularisations')->where('company_id', $co->id)->pluck('status', 'period_key')->all());
        $events = \App\Core\Notifications\NotificationEvent::where('topic_key', 'workforce.leave_accrual_to_regularise')->get();
        $this->assertSame(1, $events->pluck('entity_key')->unique()->count(), 'told once per gap');
        $this->assertSame(["leave-accrual-gap:{$co->id}:2026-09"], $events->pluck('entity_key')->unique()->values()->all());
        \Illuminate\Support\Carbon::setTestNow();
    }

    // ADR-965.2 — a deactivation then a reactivation BETWEEN two scheduler passes is still dated ; a change driven by
    // something else than the reasons (an add-on cut, the platform) is dated by the reconciliation
    public function test_a_short_interruption_between_two_passes_is_dated_and_the_reconciliation_catches_the_rest(): void
    {
        $co = $this->presenceCompany();
        \Illuminate\Support\Carbon::setTestNow('2026-12-01 08:00:00');
        // through the real engine (bulk reason removal, its own events)
        \App\Core\Modules\ModuleActivationEngine::disable($co->fresh(), 'workforce_planning', cascade: true);
        $this->assertSame('2026-12-01 08:00:00', \DB::table('module_automation_states')->where('company_id', $co->id)->where('module_key', 'workforce_planning')->value('paused_since'));
        \Illuminate\Support\Carbon::setTestNow('2026-12-01 08:20:00');
        \App\Core\Modules\ModuleActivationEngine::enable($co->fresh(), 'workforce_planning');
        $this->assertSame('2026-12-01 08:20:00', ModuleAutomationGuard::resumedAt($co, 'workforce_planning')?->format('Y-m-d H:i:s'), 'no automation ran : still dated');

        // the platform disables the module globally (no company event) : the reconciliation dates it
        \App\Core\Modules\PlatformModule::where('key', 'workforce_planning')->update(['is_enabled_globally' => false]);
        \Illuminate\Support\Carbon::setTestNow('2026-12-01 08:25:00');
        $this->artisan('modules:record-states')->assertSuccessful();
        $this->assertNull(ModuleAutomationGuard::resumedAt($co, 'workforce_planning'), 'paused');
        \App\Core\Modules\PlatformModule::where('key', 'workforce_planning')->update(['is_enabled_globally' => true]);
        \Illuminate\Support\Carbon::setTestNow('2026-12-01 08:30:00');
        $this->artisan('modules:record-states')->assertSuccessful();
        $this->assertSame('2026-12-01 08:30:00', ModuleAutomationGuard::resumedAt($co, 'workforce_planning')?->format('Y-m-d H:i:s'));
        \Illuminate\Support\Carbon::setTestNow();
    }
}
