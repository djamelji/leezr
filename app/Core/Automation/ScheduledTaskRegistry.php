<?php

namespace App\Core\Automation;

use Carbon\Carbon;
use Cron\CronExpression;

class ScheduledTaskRegistry
{
    /**
     * Static registry of all scheduled tasks with metadata.
     * Single source of truth for the Automations cockpit; kept in sync with
     * routes/console.php by ScheduledTaskRegistryConsistencyTest (drift guard).
     * Keys match the task identifier used in SchedulerInstrumentation.
     */
    private const TASKS = [
        // ── Billing ──────────────────────────────────────────
        'billing:expire-trials' => [
            'command' => 'billing:expire-trials',
            'description' => 'automations.tasks.expireTrials',
            'category' => 'billing',
            'frequency' => 'daily',
            'cron' => '0 0 * * *',
            'expected_interval_minutes' => 1440,
            'sensitive' => true,
        ],
        'billing:renew' => [
            'command' => 'billing:renew',
            'description' => 'automations.tasks.renew',
            'category' => 'billing',
            'frequency' => 'daily',
            'cron' => '0 0 * * *',
            'expected_interval_minutes' => 1440,
            'sensitive' => true,
        ],
        // BILL-SEAT-01 (Q7) — seats added above the quantity already billed for the period (after billing:renew)
        'billing:seat-recount' => [
            'command' => 'billing:seat-recount',
            'description' => 'automations.tasks.seatRecount',
            'category' => 'billing',
            'frequency' => 'daily',
            'cron' => '30 1 * * *',
            'expected_interval_minutes' => 1440,
            'sensitive' => true,
        ],
        'billing:process-dunning' => [
            'command' => 'billing:process-dunning',
            'description' => 'automations.tasks.processDunning',
            'category' => 'billing',
            'frequency' => 'daily',
            'cron' => '0 0 * * *',
            'expected_interval_minutes' => 1440,
            'sensitive' => true,
        ],
        'billing:reconcile' => [
            'command' => 'billing:reconcile',
            'description' => 'automations.tasks.reconcile',
            'category' => 'billing',
            'frequency' => 'weekly',
            'cron' => '0 0 * * 0',
            'expected_interval_minutes' => 10080,
        ],
        'billing:recover-webhooks' => [
            'command' => 'billing:recover-webhooks',
            'description' => 'automations.tasks.recoverWebhooks',
            'category' => 'billing',
            'frequency' => 'every10min',
            'cron' => '*/10 * * * *',
            'expected_interval_minutes' => 10,
        ],
        'billing:refunds-resume' => [ // ADR-962.97
            'command' => 'billing:refunds-resume',
            'description' => 'automations.tasks.refundsResume',
            'category' => 'billing',
            'frequency' => 'every10min',
            'cron' => '*/10 * * * *',
            'expected_interval_minutes' => 10,
        ],
        'storage:reconcile' => [ // ADR-963 — nightly surveillance (preview only ; corrections are explicit)
            'command' => 'storage:reconcile',
            'description' => 'automations.tasks.storageReconcile',
            'category' => 'documents',
            'frequency' => 'dailyAt0330',
            'cron' => '30 3 * * *',
            'expected_interval_minutes' => 1440,
        ],
        'storage:reservations-recover' => [ // ADR-963
            'command' => 'storage:reservations-recover',
            'description' => 'automations.tasks.storageReservationsRecover',
            'category' => 'documents',
            'frequency' => 'every15min',
            'cron' => '*/15 * * * *',
            'expected_interval_minutes' => 15,
        ],
        'billing:recover-checkouts' => [
            'command' => 'billing:recover-checkouts',
            'description' => 'automations.tasks.recoverCheckouts',
            'category' => 'billing',
            'frequency' => 'every10min',
            'cron' => '*/10 * * * *',
            'expected_interval_minutes' => 10,
        ],
        'billing:reconcile-spend-intents' => [
            'command' => 'billing:reconcile-spend-intents',
            'description' => 'automations.tasks.reconcileSpendIntents',
            'category' => 'billing',
            'frequency' => 'every5min',
            'cron' => '*/5 * * * *',
            'expected_interval_minutes' => 5,
        ],
        'billing:check-dlq' => [
            'command' => 'billing:check-dlq',
            'description' => 'automations.tasks.checkDlq',
            'category' => 'billing',
            'frequency' => 'hourly',
            'cron' => '0 * * * *',
            'expected_interval_minutes' => 60,
        ],
        'billing:check-expiring-cards' => [
            'command' => 'billing:check-expiring-cards',
            'description' => 'automations.tasks.checkExpiringCards',
            'category' => 'billing',
            'frequency' => 'daily',
            'cron' => '0 0 * * *',
            'expected_interval_minutes' => 1440,
        ],
        'billing:check-trial-expiring' => [
            'command' => 'billing:check-trial-expiring',
            'description' => 'automations.tasks.checkTrialExpiring',
            'category' => 'billing',
            'frequency' => 'daily',
            'cron' => '0 0 * * *',
            'expected_interval_minutes' => 1440,
        ],
        'billing:send-reminders' => [ // ADR-964.4
            'command' => 'billing:send-reminders',
            'description' => 'automations.tasks.sendBillingReminders',
            'category' => 'billing',
            'frequency' => 'daily',
            'cron' => '0 8 * * *',
            'expected_interval_minutes' => 1440,
        ],
        'billing:collect-scheduled' => [
            'command' => 'billing:collect-scheduled',
            'description' => 'automations.tasks.collectScheduled',
            'category' => 'billing',
            'frequency' => 'dailyAt06',
            'cron' => '0 6 * * *',
            'expected_interval_minutes' => 1440,
            'sensitive' => true,
        ],

        // ── Documents ────────────────────────────────────────
        'documents:check-expiration' => [
            'command' => 'documents:check-expiration',
            'description' => 'automations.tasks.checkExpiration',
            'category' => 'documents',
            'frequency' => 'daily',
            'cron' => '0 0 * * *',
            'expected_interval_minutes' => 1440,
        ],
        'documents:auto-renew' => [
            'command' => 'documents:auto-renew',
            'description' => 'automations.tasks.autoRenew',
            'category' => 'documents',
            'frequency' => 'dailyAt08',
            'cron' => '0 8 * * *',
            'expected_interval_minutes' => 1440,
        ],
        'documents:auto-remind' => [
            'command' => 'documents:auto-remind',
            'description' => 'automations.tasks.autoRemind',
            'category' => 'documents',
            'frequency' => 'dailyAt09',
            'cron' => '0 9 * * *',
            'expected_interval_minutes' => 1440,
        ],

        // ── System ───────────────────────────────────────────
        'markets:social-model-sync' => [ // ADR-960.1
            'command' => 'markets:social-model-sync',
            'description' => 'automations.tasks.socialModelSync',
            'category' => 'system',
            'frequency' => 'daily',
            'cron' => '10 5 * * *',
            'expected_interval_minutes' => 1440,
        ],
        'fx:rates-sync' => [
            'command' => 'fx:rates-sync',
            'description' => 'automations.tasks.fxRatesSync',
            'category' => 'system',
            'frequency' => 'every6h',
            'cron' => '0 */6 * * *',
            'expected_interval_minutes' => 360,
        ],

        // ── Workflow Engine (ADR-437) ───────────────────────────
        'workflow:reset-daily-counters' => [
            'command' => 'workflow:reset-daily-counters',
            'description' => 'automations.tasks.workflowResetCounters',
            'category' => 'system',
            'frequency' => 'daily',
            'cron' => '0 0 * * *',
            'expected_interval_minutes' => 1440,
        ],

        // ── Alert Center (ADR-438) ──────────────────────────────
        'alerts:evaluate' => [
            'command' => 'alerts:evaluate',
            'description' => 'automations.tasks.alertsEvaluate',
            'category' => 'system',
            'frequency' => 'every5min',
            'cron' => '*/5 * * * *',
            'expected_interval_minutes' => 5,
        ],
        'alerts:escalate' => [
            'command' => 'alerts:escalate',
            'description' => 'automations.tasks.alertsEscalate',
            'category' => 'system',
            'frequency' => 'every15min',
            'cron' => '*/15 * * * *',
            'expected_interval_minutes' => 15,
        ],

        // ── Registration (abandon onboarding) ─────────────────
        'registration:detect-abandoned' => [
            'command' => 'registration:detect-abandoned',
            'description' => 'automations.tasks.registrationDetectAbandoned',
            'category' => 'system',
            'frequency' => 'daily',
            'cron' => '0 8 * * *',
            'expected_interval_minutes' => 1440,
        ],

        // ── Email ────────────────────────────────────────────
        'email:fetch-inbox' => [
            'command' => 'email:fetch-inbox',
            'description' => 'automations.tasks.emailFetchInbox',
            'category' => 'system',
            'frequency' => 'everyFifteenSeconds',
            'cron' => '* * * * *',
            'expected_interval_minutes' => 1,
        ],

        // ── Usage Monitoring (P3-4) ─────────────────────────────
        'usage:collect-snapshots' => [
            'command' => 'usage:collect-snapshots',
            'description' => 'automations.tasks.usageCollectSnapshots',
            'category' => 'system',
            'frequency' => 'daily',
            'cron' => '55 23 * * *',
            'expected_interval_minutes' => 1440,
        ],
        // ADR-965.2 — réconciliation des transitions effectives des modules (pause / reprise datées)
        'modules:record-states' => [
            'command' => 'modules:record-states',
            'description' => 'automations.tasks.modulesRecordStates',
            'category' => 'system',
            'frequency' => 'every5min',
            'cron' => '*/5 * * * *',
            'expected_interval_minutes' => 5,
        ],
        // P3-a — activations et désactivations de modules programmées, exécutées à échéance (revérifiées)
        'modules:execute-due' => [
            'command' => 'modules:execute-due',
            'description' => 'automations.tasks.modulesExecuteDue',
            'category' => 'system',
            'frequency' => 'every5min',
            'cron' => '*/5 * * * *',
            'expected_interval_minutes' => 5,
        ],
        // W-HR-UX-5 (P3) — cycle de vie des congés
        // M-D.2 — DSN answers : due polls, late answers after a timeout (asked only when real sending is on), simulations
        'dsn:poll-pending' => [
            'command' => 'dsn:poll-pending',
            'description' => 'automations.tasks.dsnPollPending',
            'category' => 'workforce',
            'frequency' => 'every15min',
            'cron' => '*/15 * * * *',
            'expected_interval_minutes' => 15,
        ],
        'leave:accrue' => [
            'command' => 'leave:accrue',
            'description' => 'automations.tasks.leaveAccrue',
            'category' => 'workforce',
            'frequency' => 'monthly',
            'cron' => '0 2 1 * *',
            'expected_interval_minutes' => 43200,
        ],
        'leave:consume-due' => [
            'command' => 'leave:consume-due',
            'description' => 'automations.tasks.leaveConsumeDue',
            'category' => 'workforce',
            'frequency' => 'daily',
            'cron' => '0 1 * * *',
            'expected_interval_minutes' => 1440,
        ],
        // ADR-910 R3 (GA-12) — justificatifs d'absence : rappel aux 3/4 du délai, « en retard » à l'échéance
        'workforce:sweep-absence-justifications' => [
            'command' => 'workforce:sweep-absence-justifications',
            'description' => 'automations.tasks.absenceJustifications',
            'category' => 'workforce',
            'frequency' => 'hourly',
            'cron' => '25 * * * *',
            'expected_interval_minutes' => 60,
        ],
        // ADR-868 — balayeur de l'outbox des événements métier (socle vivant)
        'live:dispatch-pending' => [
            'command' => 'live:dispatch-pending',
            'description' => 'automations.tasks.liveDispatchPending',
            'category' => 'system',
            'frequency' => 'every_minute',
            'cron' => '* * * * *',
            'expected_interval_minutes' => 1,
        ],
        // MF-5 — fin des accès temporaires : annoncée (audit + temps réel), le serveur ne les honore déjà plus
        'access:announce-expired' => [
            'command' => 'access:announce-expired',
            'description' => 'automations.tasks.accessAnnounceExpired',
            'category' => 'system',
            'frequency' => 'every_minute',
            'cron' => '* * * * *',
            'expected_interval_minutes' => 1,
        ],
        // ADR-867 — les avenants signés entrent en vigueur à leur date d'effet
        'workforce:apply-amendments' => [
            'command' => 'workforce:apply-amendments',
            'description' => 'automations.tasks.applyAmendments',
            'category' => 'workforce',
            'frequency' => 'daily',
            'cron' => '10 0 * * *',
            'expected_interval_minutes' => 1440,
        ],
        // ADR-962.84 — dossiers préparatoires ouverts par les règles d'automatisation Discipline (aussi à chaque changement du registre)
        'workforce:discipline-automation' => [
            'command' => 'workforce:discipline-automation',
            'description' => 'automations.tasks.disciplineAutomation',
            'category' => 'workforce',
            'frequency' => 'daily',
            'cron' => '20 6 * * *',
            'expected_interval_minutes' => 1440,
        ],
        // ADR-940 — départs datés : prise d'effet le lendemain du dernier jour (aussi appliqués à la lecture et à la requête)
        'workforce:apply-departures' => [
            'command' => 'workforce:apply-departures',
            'description' => 'automations.tasks.applyDepartures',
            'category' => 'workforce',
            'frequency' => 'daily',
            'cron' => '15 0 * * *',
            'expected_interval_minutes' => 1440,
        ],
        // ADR-873 — relances (48 h) et escalades (96 h) des demandes sans réponse
        'workforce:escalate-requests' => [
            'command' => 'workforce:escalate-requests',
            'description' => 'automations.tasks.escalateRequests',
            'category' => 'workforce',
            'frequency' => 'hourly',
            'cron' => '15 * * * *',
            'expected_interval_minutes' => 60,
        ],
        // ADR-903 — détection des incidents de présence (retards, absences présumées, sorties oubliées)
        'workforce:detect-presence-incidents' => [
            'command' => 'workforce:detect-presence-incidents',
            'description' => 'automations.tasks.detectPresenceIncidents',
            'category' => 'workforce',
            'frequency' => 'every5min',
            'cron' => '*/5 * * * *',
            'expected_interval_minutes' => 5,
        ],
        // ADR-872 — ordres permanents de l'assistant (niveau 3, plafonnés, suspendables)
        'assistant:run-orders' => [
            'command' => 'assistant:run-orders',
            'description' => 'automations.tasks.assistantOrders',
            'category' => 'system',
            'frequency' => 'daily',
            'cron' => '0 8 * * *',
            'expected_interval_minutes' => 1440,
        ],
        // ADR-871 — reprises des webhooks sortants (backoff 1, 5, 15, 60 min, 6 h, puis rejet)
        'integrations:deliver-webhooks' => [
            'command' => 'integrations:deliver-webhooks',
            'description' => 'automations.tasks.deliverWebhooks',
            'category' => 'system',
            'frequency' => 'every_minute',
            'cron' => '* * * * *',
            'expected_interval_minutes' => 1,
        ],
        // ADR-870 — positions de pointage supprimées au terme de la conservation du marché (le pointage reste)
        'workforce:purge-time-positions' => [
            'command' => 'workforce:purge-time-positions',
            'description' => 'automations.tasks.purgeTimePositions',
            'category' => 'workforce',
            'frequency' => 'daily',
            'cron' => '20 0 * * *',
            'expected_interval_minutes' => 1440,
        ],
        // ADR-767 — expiration des demandes de signature échues
        'workforce:signature-expire' => [
            'command' => 'workforce:signature-expire',
            'description' => 'automations.tasks.signatureExpire',
            'category' => 'workforce',
            'frequency' => 'hourly',
            'cron' => '0 * * * *',
            'expected_interval_minutes' => 60,
        ],
        // M7 LOT 3 — trace d'audit des invitations de membres expirées
        'members:invitations-expire' => [
            'command' => 'members:invitations-expire',
            'description' => 'automations.tasks.membersInvitationsExpire',
            'category' => 'system',
            'frequency' => 'hourly',
            'cron' => '0 * * * *',
            'expected_interval_minutes' => 60,
        ],
        // ADR-796.1 — dossiers d'intégration : expiration constatée, reprise des analyses, rétention (simulation)
        // P4 — end of contract : closures reconciled, notices due sent (access is decided live, never by this run)
        'company-closures:run' => [
            'command' => 'company-closures:run',
            'description' => 'automations.tasks.companyClosuresRun',
            'category' => 'billing',
            'frequency' => 'daily',
            'cron' => '15 8 * * *',
            'expected_interval_minutes' => 1440,
        ],
        // ADR-845 — company data export archives : expiry
        'company-exports:prune' => [
            'command' => 'company-exports:prune',
            'description' => 'automations.tasks.companyExportsPrune',
            'category' => 'system',
            'frequency' => 'daily',
            'cron' => '30 3 * * *',
            'expected_interval_minutes' => 1440,
        ],
        // ADR-974.5 — company data extractions : interrupted builds recovered (new attempt or failure), their files cleaned safely
        'company-exports:reconcile' => [
            'command' => 'company-exports:reconcile',
            'description' => 'automations.tasks.companyExportsReconcile',
            'category' => 'system',
            'frequency' => 'every5min',
            'cron' => '*/5 * * * *',
            'expected_interval_minutes' => 5,
        ],
        'onboarding:expire' => [
            'command' => 'onboarding:expire',
            'description' => 'automations.tasks.onboardingExpire',
            'category' => 'system',
            'frequency' => 'hourly',
            'cron' => '15 * * * *',
            'expected_interval_minutes' => 60,
        ],
        // ADR-819 — Workforce Parrainage : rétention (anonymisation)
        'referrals:purge' => [
            'command' => 'referrals:purge',
            'description' => 'automations.tasks.referralsPurge',
            'category' => 'system',
            'frequency' => 'daily',
            'cron' => '40 3 * * *',
            'expected_interval_minutes' => 1440,
        ],
        'onboarding:scan-uploads' => [
            'command' => 'onboarding:scan-uploads',
            'description' => 'automations.tasks.onboardingScanUploads',
            'category' => 'system',
            'frequency' => 'every_ten_minutes',
            'cron' => '*/10 * * * *',
            'expected_interval_minutes' => 10,
        ],
        // ADR-967.3 — Device Manager (Platform devices, no company data) : availability sweep and retention purge
        'devices:evaluate-presence' => [
            'command' => 'devices:evaluate-presence',
            'description' => 'automations.tasks.devicesEvaluatePresence',
            'category' => 'system',
            'frequency' => 'every_minute',
            'cron' => '* * * * *',
            'expected_interval_minutes' => 1,
        ],
        // ADR-967.10 (LC-2) — Live Cockpit beat (every 15 s, synchronous)
        'cockpit:refresh' => [
            'command' => 'cockpit:refresh',
            'description' => 'automations.tasks.cockpitRefresh',
            'category' => 'system',
            'frequency' => 'every_fifteen_seconds',
            'cron' => '* * * * *',
            'expected_interval_minutes' => 1,
        ],
        'devices:prune' => [
            'command' => 'devices:prune',
            'description' => 'automations.tasks.devicesPrune',
            'category' => 'system',
            'frequency' => 'daily',
            'cron' => '50 3 * * *',
            'expected_interval_minutes' => 1440,
        ],
        'onboarding:retention' => [
            'command' => 'onboarding:retention',
            'description' => 'automations.tasks.onboardingRetention',
            'category' => 'system',
            'frequency' => 'daily',
            'cron' => '30 3 * * *',
            'expected_interval_minutes' => 1440,
        ],
    ];

    // ── Accessors ─────────────────────────────────────────

    public static function all(): array
    {
        return self::TASKS;
    }

    public static function get(string $task): ?array
    {
        return self::TASKS[$task] ?? null;
    }

    public static function exists(string $task): bool
    {
        return isset(self::TASKS[$task]);
    }

    public static function names(): array
    {
        return array_keys(self::TASKS);
    }

    public static function command(string $task): ?string
    {
        return self::TASKS[$task]['command'] ?? null;
    }

    /**
     * Sensitive tasks perform mass financial mutations (renewals, dunning, trial
     * expiry, scheduled collection). Manual execution from the cockpit must be gated
     * by an explicit confirmation + a dedicated permission — never freely triggerable.
     */
    public static function isSensitive(string $task): bool
    {
        return (bool) (self::TASKS[$task]['sensitive'] ?? false);
    }

    // ── Health computation ─────────────────────────────────

    /**
     * Compute health status for a task based on its last run.
     *
     * @return 'ok'|'delayed'|'broken'|'unknown'
     */
    public static function computeHealth(string $task, ?ScheduledTaskRun $lastRun): string
    {
        $meta = self::get($task);
        if (! $meta) {
            return 'broken';
        }

        if (! $lastRun) {
            return 'unknown';
        }

        $expectedMinutes = $meta['expected_interval_minutes'];
        $minutesSinceRun = $lastRun->started_at
            ? $lastRun->started_at->diffInMinutes(now())
            : PHP_INT_MAX;

        if ($lastRun->status === 'failed') {
            return 'broken';
        }

        if ($lastRun->status === 'running') {
            // Running for more than 10 minutes is suspicious
            return $minutesSinceRun > 10 ? 'delayed' : 'ok';
        }

        // status = success
        if ($minutesSinceRun > $expectedMinutes * 2) {
            return 'broken';
        }

        if ($minutesSinceRun > $expectedMinutes * 1.1) {
            return 'delayed';
        }

        return 'ok';
    }

    // ── Next run calculation (UPGRADE) ─────────────────────

    /**
     * Calculate next run time from cron expression.
     */
    public static function nextRunAt(string $task): ?Carbon
    {
        $meta = self::get($task);
        if (! $meta) {
            return null;
        }

        try {
            $cron = new CronExpression($meta['cron']);

            return Carbon::instance($cron->getNextRunDate());
        } catch (\Throwable) {
            return null;
        }
    }

    // ── Global scheduler health (UPGRADE) ──────────────────

    /**
     * Scheduler liveness, driven by the per-minute heartbeat (scheduler:heartbeat) —
     * NOT by business-task history (which only runs every few minutes and is wiped on
     * a staging reset). Distinguishes:
     *   - 'unknown' : no heartbeat recorded yet (fresh boot / right after a reset).
     *                 Never promoted to 'ok' — absence of a signal is not health.
     *   - 'ok'      : heartbeat within the healthy window → cron is firing.
     *   - 'silent'  : heartbeat late (a few minutes) → possibly a transient delay.
     *   - 'dead'    : heartbeat stale beyond the dead threshold → cron stopped.
     *
     * `last_activity_at` keeps reporting the last business run so the cockpit can tell
     * "scheduler alive but no business task has run yet" apart from "scheduler alive
     * and working".
     *
     * @return array{status: 'ok'|'silent'|'dead'|'unknown', last_heartbeat_at: ?string, heartbeat_age_seconds: ?int, last_activity_at: ?string, business_runs_recorded: bool, never_started: bool, phase: 'starting'|'never_started'|'active'|'late'|'stale'}
     */
    public static function globalHealth(?int $okThresholdSeconds = null, ?int $deadThresholdSeconds = null): array
    {
        $okThresholdSeconds ??= (int) config('automations.heartbeat_ok_seconds', 180);
        $deadThresholdSeconds ??= (int) config('automations.heartbeat_dead_seconds', 300);

        $row = SchedulerHeartbeat::query()->first();
        $lastBeat = $row?->beat_at;
        $lastRun = ScheduledTaskRun::query()->latest('started_at')->first();
        $lastActivityAt = $lastRun?->started_at?->toIso8601String();

        if ($lastBeat === null) {
            // No liveness signal at all → unknown (NOT dead, NOT ok). ADR-972 : `never_started` says, for every consumer
            // alike, that the scheduler is INACTIVE (no heartbeat ever, beyond the startup grace or with no install anchor).
            return [
                'status' => 'unknown',
                'last_heartbeat_at' => null,
                'heartbeat_age_seconds' => null,
                'last_activity_at' => $lastActivityAt,
                'business_runs_recorded' => $lastRun !== null,
                'never_started' => $never = self::neverStarted($row?->installed_at),
                'phase' => $never ? 'never_started' : 'starting',
            ];
        }

        $ageSeconds = (int) abs($lastBeat->diffInSeconds(now()));

        $status = 'ok';
        if ($ageSeconds > $deadThresholdSeconds) {
            $status = 'dead';
        } elseif ($ageSeconds > $okThresholdSeconds) {
            $status = 'silent';
        }

        return [
            'status' => $status,
            'last_heartbeat_at' => $lastBeat->toIso8601String(),
            'heartbeat_age_seconds' => $ageSeconds,
            'last_activity_at' => $lastActivityAt,
            'business_runs_recorded' => $lastRun !== null,
            'never_started' => false,
            // ADR-972.1 — one shared vocabulary : starting | never_started | active | late | stale (a failing TASK is per task)
            'phase' => match ($status) { 'ok' => 'active', 'silent' => 'late', default => 'stale' },
        ];
    }

    /**
     * ADR-972 — no heartbeat ever AND the startup grace is over (or was never anchored) : the scheduler is inactive. Within
     * the grace after an install / deploy it is « starting ». One rule for the probe, the cockpit and the system health.
     */
    public static function neverStarted(?\DateTimeInterface $installedAt): bool
    {
        if ($installedAt === null) {
            return true;
        }

        return abs(now()->diffInSeconds($installedAt)) > (int) config('automations.heartbeat_grace_seconds', 600);
    }

    // ── Queue stats ──────────────────────────────────────────

    /**
     * Gather queue statistics from jobs/failed_jobs tables.
     */
    /** ADR-968.7 — every queue the application dispatches to (billing and billing-slow were not supervised) */
    /** ADR-973 — derived from QueueTopology : a queue declared there is supervised here, never forgotten (proof queues aside) */
    public const QUEUES = ['default', 'ai', 'long', 'billing', 'billing-slow', 'exports'];

    /**
     * Pending and failed (24 h) jobs PER QUEUE, with the measure's instant and whether it is measurable at all : the counts
     * read the database queue tables — with another queue driver they say nothing, and a source that cannot be measured is
     * reported « measurable: false », never as a healthy 0.
     */
    public static function queueStats(): array
    {
        $since = now()->subDay();
        $measurable = config('queue.default') === 'database';
        $pending = $measurable ? \DB::table('jobs')->whereIn('queue', self::QUEUES)->selectRaw('queue, count(*) as c')->groupBy('queue')->pluck('c', 'queue') : collect();
        $failed = \DB::table('failed_jobs')->where('failed_at', '>=', $since)->whereIn('queue', self::QUEUES)->selectRaw('queue, count(*) as c')->groupBy('queue')->pluck('c', 'queue');
        $out = ['measurable' => $measurable, 'driver' => (string) config('queue.default'), 'measured_at' => now()->toIso8601String()];
        foreach (self::QUEUES as $q) {
            $k = str_replace('-', '_', $q);
            $out["queue_{$k}_pending"] = $measurable ? (int) ($pending[$q] ?? 0) : null;
            $out["queue_{$k}_failed_24h"] = (int) ($failed[$q] ?? 0);
        }
        $out['queue_pending_total'] = $measurable ? (int) $pending->sum() : null;
        $out['queue_failed_24h_total'] = (int) $failed->sum();

        return $out;
    }

    // ── Output parsing (UPGRADE — future metrics) ──────────

    /**
     * Attempt to parse structured output from a task run.
     * Supports JSON output or falls back to raw text.
     *
     * @return array{type: 'json'|'text', data: mixed}
     */
    public static function parseOutput(?string $output): array
    {
        if (! $output || trim($output) === '') {
            return ['type' => 'text', 'data' => null];
        }

        // Try JSON first (future: commands can output {"metrics": {...}})
        $trimmed = trim($output);
        if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return ['type' => 'json', 'data' => $decoded];
            }
        }

        return ['type' => 'text', 'data' => $trimmed];
    }
}
