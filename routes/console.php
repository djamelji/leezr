<?php

use App\Core\Automation\SchedulerInstrumentation as SI;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ── Scheduler heartbeat (infra, every minute) ────────────
// Proves the cron (schedule:run) is firing, independent of business-task history.
// NOT a cockpit business task: excluded from ScheduledTaskRegistry by convention
// (see ScheduledTaskRegistryConsistencyTest::REGISTRY_EXCLUSIONS). No instrumentation
// (no ScheduledTaskRun bloat), always-on (no enable/disable).
Schedule::command('scheduler:heartbeat')->everyMinute()->withoutOverlapping();
Schedule::command('workforce:discipline-automation')->dailyAt('06:20')->withoutOverlapping(); // ADR-962.84 (also evaluated at each registry change)
Schedule::command('workforce:apply-departures')->dailyAt('00:15')->withoutOverlapping(); // ADR-940 (also applied when people are read)
// ADR-960.1 — official social parameters (minimum wage, ceiling…) then the automatic validation ; only where automatic
// application is on (off in production until the owner turns it on)
Schedule::command('markets:social-model-sync')->dailyAt('05:10')->withoutOverlapping()->when(fn () => (bool) config('regulatory.auto_apply'));

// ── Workforce Smart Planning (ADR-717) ───────────────────
// Filet de durabilité de l'outbox de notifications : rattrape les intentions non envoyées
// (crash post-commit, échec transitoire). Always-on, non piloté par le cockpit (cf. REGISTRY_EXCLUSIONS).
Schedule::command('workforce:flush-planning-notifications')->everyMinute()->withoutOverlapping();
Schedule::command('access:announce-expired')->everyMinute()->withoutOverlapping(); // MF-5 : temporary accesses ending (menus refresh)
// ADR-868 — outbox sweeper: dispatch events whose after-commit dispatch did not complete, prune old ones.
Schedule::command('live:dispatch-pending')->everyMinute()->withoutOverlapping();
// M-D.2 — DSN : polls the answers due and asks the late ones (nothing is sent ; with real sending off, nothing is asked)
Schedule::command('dsn:poll-pending')->everyFifteenMinutes()->withoutOverlapping();
// ADR-867 — signed contract amendments become effective on their date (idempotent).
Schedule::command('workforce:apply-amendments')->dailyAt('00:10')->withoutOverlapping();
Schedule::command('workforce:purge-time-positions')->dailyAt('00:20')->withoutOverlapping(); // ADR-870

// ── FX ───────────────────────────────────────────────────
// FX rate refresh every 6 hours (ADR-104)
Schedule::command('fx:rates-sync')->cron('0 */6 * * *')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/fx-rates-sync.log'))
    ->when(SI::enabled('fx:rates-sync'))
    ->before(SI::before('fx:rates-sync'))
    ->onSuccess(SI::onSuccess('fx:rates-sync'))
    ->onFailure(SI::onFailure('fx:rates-sync'));

// ── Billing ──────────────────────────────────────────────
// Subscription auto-renewal — daily (ADR-223)
Schedule::command('billing:renew')->daily()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-renew.log'))
    ->when(SI::enabled('billing:renew'))
    ->before(SI::before('billing:renew'))
    ->onSuccess(SI::onSuccess('billing:renew'))
    ->onFailure(SI::onFailure('billing:renew'));

// BILL-SEAT-01 (Q7) — per-seat recount : seats added above the period's billed quantity, after billing:renew
Schedule::command('billing:seat-recount')->dailyAt('01:30')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-seat-recount.log'))
    ->when(SI::enabled('billing:seat-recount'))
    ->before(SI::before('billing:seat-recount'))
    ->onSuccess(SI::onSuccess('billing:seat-recount'))
    ->onFailure(SI::onFailure('billing:seat-recount'));

// Dunning retry — daily (ADR-136)
Schedule::command('billing:process-dunning')->daily()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-process-dunning.log'))
    ->when(SI::enabled('billing:process-dunning'))
    ->before(SI::before('billing:process-dunning'))
    ->onSuccess(SI::onSuccess('billing:process-dunning'))
    ->onFailure(SI::onFailure('billing:process-dunning'));

// Reconciliation — weekly (ADR-140)
Schedule::command('billing:reconcile')->weekly()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-reconcile.log'))
    ->when(SI::enabled('billing:reconcile'))
    ->before(SI::before('billing:reconcile'))
    ->onSuccess(SI::onSuccess('billing:reconcile'))
    ->onFailure(SI::onFailure('billing:reconcile'));

// Canonical storage reconciliation — nightly SURVEILLANCE (preview : reports, corrects nothing ; the corrections stay
// explicit with --apply). Every producer writes through TenantStorage since 5bis-2 (ADR-963)
Schedule::command('storage:reconcile', ['--scan'])->dailyAt('03:30')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/storage-reconcile.log'))
    ->when(SI::enabled('storage:reconcile'))
    ->before(SI::before('storage:reconcile'))
    ->onSuccess(SI::onSuccess('storage:reconcile'))
    ->onFailure(SI::onFailure('storage:reconcile'));

// Storage reservations abandoned by an interrupted upload — every 15 minutes (ADR-963)
Schedule::command('storage:reservations-recover')->everyFifteenMinutes()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/storage-reservations-recover.log'))
    ->when(SI::enabled('storage:reservations-recover'))
    ->before(SI::before('storage:reservations-recover'))
    ->onSuccess(SI::onSuccess('storage:reservations-recover'))
    ->onFailure(SI::onFailure('storage:reservations-recover'));

// Uncertain bank refunds — every 10 minutes, same idempotency key, < 23 h (ADR-962.97)
Schedule::command('billing:refunds-resume')->everyTenMinutes()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-refunds-resume.log'))
    ->when(SI::enabled('billing:refunds-resume'))
    ->before(SI::before('billing:refunds-resume'))
    ->onSuccess(SI::onSuccess('billing:refunds-resume'))
    ->onFailure(SI::onFailure('billing:refunds-resume'));

// Webhook recovery — every 10 minutes (ADR-228)
Schedule::command('billing:recover-webhooks')->everyTenMinutes()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-recover-webhooks.log'))
    ->when(SI::enabled('billing:recover-webhooks'))
    ->before(SI::before('billing:recover-webhooks'))
    ->onSuccess(SI::onSuccess('billing:recover-webhooks'))
    ->onFailure(SI::onFailure('billing:recover-webhooks'));

// Checkout recovery — every 10 minutes (ADR-229)
Schedule::command('billing:recover-checkouts')->everyTenMinutes()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-recover-checkouts.log'))
    ->when(SI::enabled('billing:recover-checkouts'))
    ->before(SI::before('billing:recover-checkouts'))
    ->onSuccess(SI::onSuccess('billing:recover-checkouts'))
    ->onFailure(SI::onFailure('billing:recover-checkouts'));

// Billing Lot 6b — immediate settlements : lost webhooks, paid-not-activated retries, confirmed expiries
Schedule::command('billing:reconcile-spend-intents')->everyFiveMinutes()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-reconcile-spend-intents.log'))
    ->when(SI::enabled('billing:reconcile-spend-intents'))
    ->before(SI::before('billing:reconcile-spend-intents'))
    ->onSuccess(SI::onSuccess('billing:reconcile-spend-intents'))
    ->onFailure(SI::onFailure('billing:reconcile-spend-intents'));

// Dead letter queue monitoring — hourly (ADR-266)
Schedule::command('billing:check-dlq')->hourly()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-check-dlq.log'))
    ->when(SI::enabled('billing:check-dlq'))
    ->before(SI::before('billing:check-dlq'))
    ->onSuccess(SI::onSuccess('billing:check-dlq'))
    ->onFailure(SI::onFailure('billing:check-dlq'));

// Card expiry notifications — daily (ADR-272)
Schedule::command('billing:check-expiring-cards')->daily()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-check-expiring-cards.log'))
    ->when(SI::enabled('billing:check-expiring-cards'))
    ->before(SI::before('billing:check-expiring-cards'))
    ->onSuccess(SI::onSuccess('billing:check-expiring-cards'))
    ->onFailure(SI::onFailure('billing:check-expiring-cards'));

// Trial expiry notifications — daily (ADR-272)
Schedule::command('billing:check-trial-expiring')->daily()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-check-trial-expiring.log'))
    ->when(SI::enabled('billing:check-trial-expiring'))
    ->before(SI::before('billing:check-trial-expiring'))
    ->onSuccess(SI::onSuccess('billing:check-trial-expiring'))
    ->onFailure(SI::onFailure('billing:check-trial-expiring'));

// Billing reminders — invoice due soon, incomplete billing identity during a trial — daily (ADR-964.4)
Schedule::command('billing:send-reminders')->dailyAt('08:00')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-send-reminders.log'))
    ->when(SI::enabled('billing:send-reminders'))
    ->before(SI::before('billing:send-reminders'))
    ->onSuccess(SI::onSuccess('billing:send-reminders'))
    ->onFailure(SI::onFailure('billing:send-reminders'));

// Trial auto-expiration — daily (ADR-360)
Schedule::command('billing:expire-trials')->daily()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-expire-trials.log'))
    ->when(SI::enabled('billing:expire-trials'))
    ->before(SI::before('billing:expire-trials'))
    ->onSuccess(SI::onSuccess('billing:expire-trials'))
    ->onFailure(SI::onFailure('billing:expire-trials'));

// Scheduled SEPA debits collection — daily at 06:00 (ADR-328 S2)
Schedule::command('billing:collect-scheduled')->dailyAt('06:00')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/billing-collect-scheduled.log'))
    ->when(SI::enabled('billing:collect-scheduled'))
    ->before(SI::before('billing:collect-scheduled'))
    ->onSuccess(SI::onSuccess('billing:collect-scheduled'))
    ->onFailure(SI::onFailure('billing:collect-scheduled'));

// ── Documents ────────────────────────────────────────────
// Document expiration check — daily (ADR-389)
Schedule::command('documents:check-expiration')->daily()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/documents-check-expiration.log'))
    ->when(SI::enabled('documents:check-expiration'))
    ->before(SI::before('documents:check-expiration'))
    ->onSuccess(SI::onSuccess('documents:check-expiration'))
    ->onFailure(SI::onFailure('documents:check-expiration'));

// Document auto-renew — daily at 08:00 (ADR-397)
Schedule::command('documents:auto-renew')->dailyAt('08:00')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/documents-auto-renew.log'))
    ->when(SI::enabled('documents:auto-renew'))
    ->before(SI::before('documents:auto-renew'))
    ->onSuccess(SI::onSuccess('documents:auto-renew'))
    ->onFailure(SI::onFailure('documents:auto-renew'));

// Document auto-remind — daily at 09:00 (ADR-397)
Schedule::command('documents:auto-remind')->dailyAt('09:00')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/documents-auto-remind.log'))
    ->when(SI::enabled('documents:auto-remind'))
    ->before(SI::before('documents:auto-remind'))
    ->onSuccess(SI::onSuccess('documents:auto-remind'))
    ->onFailure(SI::onFailure('documents:auto-remind'));

// ── Workforce Signature (ADR-767) ────────────────────────
// Expire overdue signature requests + revoke their pending signing links — hourly.
Schedule::command('workforce:signature-expire')->hourly()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/workforce-signature-expire.log'))
    ->when(SI::enabled('workforce:signature-expire'))
    ->before(SI::before('workforce:signature-expire'))
    ->onSuccess(SI::onSuccess('workforce:signature-expire'))
    ->onFailure(SI::onFailure('workforce:signature-expire'));

// ── Members invitations (M7 LOT 3) ───────────────────────
// Trace (audit) the pending invitations whose validity has passed — hourly, idempotent.
Schedule::command('members:invitations-expire')->hourly()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/members-invitations-expire.log'))
    ->when(SI::enabled('members:invitations-expire'))
    ->before(SI::before('members:invitations-expire'))
    ->onSuccess(SI::onSuccess('members:invitations-expire'))
    ->onFailure(SI::onFailure('members:invitations-expire'));

// ── Onboarding files (ADR-796.1) ─────────────────────────
// Expiry recorded by an explicit service (reads never write) — hourly, idempotent, audited.
Schedule::command('onboarding:expire')->cron('15 * * * *')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/onboarding-expire.log'))
    ->when(SI::enabled('onboarding:expire'))
    ->before(SI::before('onboarding:expire'))
    ->onSuccess(SI::onSuccess('onboarding:expire'))
    ->onFailure(SI::onFailure('onboarding:expire'));

// ADR-845 (M8) — expired company data export archives deleted (rows kept as trace) — daily, idempotent.
// ADR-974.5 — interrupted company data extractions : detected about a lease (600 s) + 5 min after their last heartbeat
Schedule::command('company-exports:reconcile')->everyFiveMinutes()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/company-exports-reconcile.log'))
    ->when(SI::enabled('company-exports:reconcile'))
    ->before(SI::before('company-exports:reconcile'))
    ->onSuccess(SI::onSuccess('company-exports:reconcile'))
    ->onFailure(SI::onFailure('company-exports:reconcile'));
Schedule::command('company-exports:prune')->cron('30 3 * * *')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/company-exports-prune.log'))
    ->when(SI::enabled('company-exports:prune'))
    ->before(SI::before('company-exports:prune'))
    ->onSuccess(SI::onSuccess('company-exports:prune'))
    ->onFailure(SI::onFailure('company-exports:prune'));

// P4 — end of contract : closures reconciled, notices due (D-P4-3) ; access never depends on this run
Schedule::command('company-closures:run')->cron('15 8 * * *')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/company-closures-run.log'))
    ->when(SI::enabled('company-closures:run'))
    ->before(SI::before('company-closures:run'))
    ->onSuccess(SI::onSuccess('company-closures:run'))
    ->onFailure(SI::onFailure('company-closures:run'));

// ── Devices (ADR-967.3) — Platform devices, no company data ──
Schedule::command('devices:evaluate-presence')->everyMinute()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/devices-evaluate-presence.log'))
    ->when(SI::enabled('devices:evaluate-presence'))
    ->before(SI::before('devices:evaluate-presence'))
    ->onSuccess(SI::onSuccess('devices:evaluate-presence'))
    ->onFailure(SI::onFailure('devices:evaluate-presence'));
// ADR-967.10 (LC-2) — Live Cockpit beat : journal recovery, displayed metrics refresh, retention. SYNCHRONOUS (ADR-973 :
// no job, nothing routed), every 15 s, never two at once.
Schedule::command('cockpit:refresh')->everyFifteenSeconds()->withoutOverlapping()
    ->when(SI::enabled('cockpit:refresh'))
    ->before(SI::before('cockpit:refresh'))
    ->onSuccess(SI::onSuccess('cockpit:refresh'))
    ->onFailure(SI::onFailure('cockpit:refresh'));
Schedule::command('devices:prune')->cron('50 3 * * *')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/devices-prune.log'))
    ->when(SI::enabled('devices:prune'))
    ->before(SI::before('devices:prune'))
    ->onSuccess(SI::onSuccess('devices:prune'))
    ->onFailure(SI::onFailure('devices:prune'));

// Recovery of quarantined deposits (worker down / engine unavailable) — fail-closed, idempotent.
Schedule::command('onboarding:scan-uploads')->everyTenMinutes()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/onboarding-scan-uploads.log'))
    ->when(SI::enabled('onboarding:scan-uploads'))
    ->before(SI::before('onboarding:scan-uploads'))
    ->onSuccess(SI::onSuccess('onboarding:scan-uploads'))
    ->onFailure(SI::onFailure('onboarding:scan-uploads'));

// Retention : DRY RUN by default (report only). A real purge requires ONBOARDING_RETENTION_AUTO_APPLY=true,
// an explicit decision after legal validation per market — never enabled automatically.
Schedule::command('onboarding:retention'.(config('onboarding.retention.auto_apply') ? ' --apply' : ''))->dailyAt('03:30')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/onboarding-retention.log'))
    ->when(SI::enabled('onboarding:retention'))
    ->before(SI::before('onboarding:retention'))
    ->onSuccess(SI::onSuccess('onboarding:retention'))
    ->onFailure(SI::onFailure('onboarding:retention'));

// ── Workflow Engine (ADR-437) ────────────────────────────
// Reset daily execution counters at midnight
Schedule::command('workflow:reset-daily-counters')->daily()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/workflow-reset-daily-counters.log'))
    ->when(SI::enabled('workflow:reset-daily-counters'))
    ->before(SI::before('workflow:reset-daily-counters'))
    ->onSuccess(SI::onSuccess('workflow:reset-daily-counters'))
    ->onFailure(SI::onFailure('workflow:reset-daily-counters'));

// ── Alert Center (ADR-438) ──────────────────────────────
// Evaluate alert rules every 5 minutes
Schedule::command('alerts:evaluate')->everyFiveMinutes()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/alerts-evaluate.log'))
    ->when(SI::enabled('alerts:evaluate'))
    ->before(SI::before('alerts:evaluate'))
    ->onSuccess(SI::onSuccess('alerts:evaluate'))
    ->onFailure(SI::onFailure('alerts:evaluate'));

// Escalate unacknowledged critical alerts every 15 minutes (ADR-469)
Schedule::command('alerts:escalate')->everyFifteenMinutes()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/alerts-escalate.log'))
    ->when(SI::enabled('alerts:escalate'))
    ->before(SI::before('alerts:escalate'))
    ->onSuccess(SI::onSuccess('alerts:escalate'))
    ->onFailure(SI::onFailure('alerts:escalate'));

// ── Usage Monitoring (P3-4) ────────────────────────────
// Collect daily usage snapshots at 23:55
Schedule::command('usage:collect-snapshots')->dailyAt('23:55')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/usage-collect-snapshots.log'))
    ->when(SI::enabled('usage:collect-snapshots'))
    ->before(SI::before('usage:collect-snapshots'))
    ->onSuccess(SI::onSuccess('usage:collect-snapshots'))
    ->onFailure(SI::onFailure('usage:collect-snapshots'));

// ── Email IMAP fetch ───────────────────────────────────
// ADR-613: every 15s (was every minute) — measured arrival→import latency was ~45-70s (the cron
// wait window; delivery to the mailbox is <1s). Sub-minute polling brings it to ≤~15s without a
// persistent IDLE daemon. Safe: real fetch ≈ <1s; withoutOverlapping(10) holds a 10-min mutex so a
// hung run self-heals and never piles up; IMAP/Redis unavailability degrade gracefully; dedup by
// Message-ID so re-runs never duplicate or touch history.
Schedule::command('email:fetch-inbox')->everyFifteenSeconds()->withoutOverlapping(10)
    // ADR-946.5 — the file SchedulerInstrumentation::captureOutput reads, so a failed run keeps its reason
    ->appendOutputTo(storage_path('logs/scheduler/emailfetch-inbox.log'))
    ->when(SI::enabled('email:fetch-inbox'))
    ->before(SI::before('email:fetch-inbox'))
    ->onSuccess(SI::onSuccess('email:fetch-inbox'))
    ->onFailure(SI::onFailure('email:fetch-inbox'));

// ── Registration funnel (P3-1) ────────────────────────
// Detect abandoned registrations — daily at 08:00
Schedule::command('registration:detect-abandoned')->dailyAt('08:00')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/registration-detect-abandoned.log'))
    ->when(SI::enabled('registration:detect-abandoned'))
    ->before(SI::before('registration:detect-abandoned'))
    ->onSuccess(SI::onSuccess('registration:detect-abandoned'))
    ->onFailure(SI::onFailure('registration:detect-abandoned'));

// ── Workforce leave lifecycle (W-HR-UX-5 P3) ───────────
// Monthly accrual — 1st of the month at 02:00. Idempotent per (employee,type,month).
Schedule::command('leave:accrue')->monthlyOn(1, '02:00')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/leave-accrue.log'))
    ->when(SI::enabled('leave:accrue'))->before(SI::before('leave:accrue'))->onSuccess(SI::onSuccess('leave:accrue'))->onFailure(SI::onFailure('leave:accrue')); // ADR-910 R3 : monitored

// Consume approved leaves whose start date has arrived — daily at 01:00. Idempotent per request.
Schedule::command('leave:consume-due')->dailyAt('01:00')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/leave-consume-due.log'))
    ->when(SI::enabled('leave:consume-due'))->before(SI::before('leave:consume-due'))->onSuccess(SI::onSuccess('leave:consume-due'))->onFailure(SI::onFailure('leave:consume-due')); // ADR-910 R3 : monitored

// ADR-910 R3 (GA-12) — supporting documents of absences : reminders and LATE deadlines, hourly, monitored, idempotent
Schedule::command('workforce:sweep-absence-justifications')->hourlyAt(25)->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/workforce-sweep-absence-justifications.log'))
    ->when(SI::enabled('workforce:sweep-absence-justifications'))->before(SI::before('workforce:sweep-absence-justifications'))
    ->onSuccess(SI::onSuccess('workforce:sweep-absence-justifications'))->onFailure(SI::onFailure('workforce:sweep-absence-justifications'));

// ADR-819 — Workforce Parrainage : rétention (anonymisation des parrainages clos après la durée de l'entreprise)
Schedule::command('referrals:purge')->dailyAt('03:40')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler/referrals-purge.log'))
    ->when(SI::enabled('referrals:purge'))
    ->before(SI::before('referrals:purge'))
    ->onSuccess(SI::onSuccess('referrals:purge'))
    ->onFailure(SI::onFailure('referrals:purge'));
Schedule::command('integrations:deliver-webhooks')->everyMinute()->withoutOverlapping(); // ADR-871
Schedule::command('assistant:run-orders')->dailyAt('08:00')->withoutOverlapping(); // ADR-872 (runs on Mondays)
Schedule::command('workforce:escalate-requests')->hourlyAt(15)->withoutOverlapping(); // ADR-873
Schedule::command('modules:record-states')->everyFiveMinutes()->withoutOverlapping(); // ADR-965.2 : reconciliation of module transitions
Schedule::command('modules:execute-due')->everyFiveMinutes()->withoutOverlapping(); // P3-a : scheduled module activations / deactivations
Schedule::command('workforce:detect-presence-incidents')->everyFiveMinutes()->withoutOverlapping(); // ADR-903 : presence incidents
