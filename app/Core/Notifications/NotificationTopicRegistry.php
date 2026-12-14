<?php

namespace App\Core\Notifications;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Platform\Models\PlatformUser;

/**
 * Declarative registry of all notification topics.
 * Single source of truth for what notification topics exist.
 * The DB table (notification_topics) stores metadata; this class seeds them.
 */
class NotificationTopicRegistry
{
    private static array $topics = [];

    /**
     * Category → required company permission mapping.
     * null = universal (all users see it).
     * Single source of truth for permission gating — ADR-382.
     */
    public const CATEGORY_PERMISSIONS = [
        'billing' => 'billing.manage',
        'documents' => 'documents.manage',
        'members' => 'members.view',
        'modules' => 'modules.manage',
        'security' => null,
        'support' => 'support.view',
        'system' => null,
        // ADR-715 — catégorie Workforce UNIVERSELLE : les salariés (sans permission *.manage) doivent
        // recevoir leurs notifications de planning. null = aucun filtre de permission.
        'workforce' => null,
    ];

    /**
     * Category → required platform permission mapping — ADR-382.
     * null = universal (all platform admins receive it).
     */
    public const PLATFORM_CATEGORY_PERMISSIONS = [
        'billing' => 'view_billing',
        'support' => 'manage_support',
        'security' => null,
        'system' => null,
    ];

    /** Categories where in_app channel is forced-on (cannot be disabled). */
    public const LOCKED_CATEGORIES = ['security'];

    /** Commercial bundle metadata per category (company). */
    public const BUNDLE_META = [
        'billing' => ['icon' => 'tabler-receipt-2', 'color' => 'warning'],
        'documents' => ['icon' => 'tabler-file-certificate', 'color' => 'info'],
        'members' => ['icon' => 'tabler-users', 'color' => 'info'],
        'modules' => ['icon' => 'tabler-puzzle', 'color' => 'primary'],
        'security' => ['icon' => 'tabler-shield-lock', 'color' => 'error'],
        'support' => ['icon' => 'tabler-headset', 'color' => 'success'],
        'workforce' => ['icon' => 'tabler-calendar', 'color' => 'primary'],
    ];

    /** Bundle metadata per category (platform). */
    public const PLATFORM_BUNDLE_META = [
        'billing' => ['icon' => 'tabler-credit-card', 'color' => 'warning'],
        'support' => ['icon' => 'tabler-headset', 'color' => 'success'],
        'security' => ['icon' => 'tabler-shield-lock', 'color' => 'error'],
        'system' => ['icon' => 'tabler-settings-cog', 'color' => 'primary'],
    ];

    public static function permissionForCategory(string $category): ?string
    {
        return static::CATEGORY_PERMISSIONS[$category] ?? null;
    }

    /**
     * Return company-scoped categories that a user has permission to access.
     * Owner sees all.
     */
    public static function categoriesForUser(User $user, Company $company): array
    {
        // Use DB (NotificationTopic model) — the in-memory registry is only populated during seeding
        $allCategories = NotificationTopic::active()
            ->forScope('company')
            ->distinct()
            ->pluck('category');

        if ($user->isOwnerOf($company)) {
            return $allCategories->values()->all();
        }

        return $allCategories->filter(function ($cat) use ($user, $company) {
            $perm = static::CATEGORY_PERMISSIONS[$cat] ?? null;

            return $perm === null || $user->hasCompanyPermission($company, $perm);
        })->values()->all();
    }

    /**
     * Return platform-scoped categories that a platform admin has permission to access.
     * Super admin sees all. — ADR-382.
     */
    public static function platformCategoriesForAdmin(PlatformUser $admin): array
    {
        $allCategories = NotificationTopic::active()
            ->forScope('platform')
            ->distinct()
            ->pluck('category');

        if ($admin->isSuperAdmin()) {
            return $allCategories->values()->all();
        }

        return $allCategories->filter(function ($cat) use ($admin) {
            $perm = static::PLATFORM_CATEGORY_PERMISSIONS[$cat] ?? null;

            return $perm === null || $admin->hasPermission($perm);
        })->values()->all();
    }

    public static function register(array $topics): void
    {
        foreach ($topics as $key => $definition) {
            static::$topics[$key] = $definition;
        }
    }

    public static function all(): array
    {
        return static::$topics;
    }

    public static function forScope(string $scope): array
    {
        return array_filter(static::$topics, fn ($t) => $t['scope'] === $scope || $t['scope'] === 'both');
    }

    public static function sync(): void
    {
        foreach (static::$topics as $key => $definition) {
            // ADR-832 — category/scope/description define the topic (code) ; label, icon, severity, channels,
            // order and activation are edited in Platform › Notifications : they evolve only while unchanged.
            \App\Core\System\SystemSync::reconcile('notification_topics', NotificationTopic::class, ['key' => $key],
                code: [
                    'description' => $definition['description'] ?? null,
                    'category' => $definition['category'],
                    'scope' => $definition['scope'],
                ],
                administered: [
                    'label' => $definition['label'],
                    'icon' => $definition['icon'],
                    'severity' => $definition['severity'] ?? 'info',
                    'default_channels' => $definition['default_channels'],
                    'is_active' => $definition['is_active'] ?? true,
                    'sort_order' => $definition['sort_order'] ?? 0,
                ],
            );
        }
    }

    public static function boot(): void
    {
        static::register([
            // ─── ADR-819 — Workforce Parrainage : candidature reçue (consentie) ─────────────────
            'workforce.referral_received' => [
                'label' => 'Referral application received',
                'category' => 'workforce',
                'scope' => 'company',
                'icon' => 'tabler-heart-handshake',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 30,
                'description' => 'A relative recommended by an employee has applied.',
            ],
            // ─── Workforce planning topics (ADR-715) ─────────────────
            'workforce.planning_published' => [
                'label' => 'Planning published',
                'category' => 'workforce',
                'scope' => 'company',
                'icon' => 'tabler-calendar-check',
                'severity' => 'info',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 1,
                'description' => 'Your work schedule has been published.',
            ],
            'workforce.planning_changed' => [
                'label' => 'Planning changed',
                'category' => 'workforce',
                'scope' => 'company',
                'icon' => 'tabler-calendar-cog',
                'severity' => 'info',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 2,
                'description' => 'Your published schedule has changed.',
            ],
            // ─── ADR-873 — announcements and request escalation (in-app) ──
            'workforce.announcement' => [
                'label' => 'Announcement',
                'category' => 'workforce',
                'scope' => 'company',
                'icon' => 'tabler-speakerphone',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 6,
                'description' => 'A new company announcement.',
            ],
            'workforce.request_reminded' => [
                'label' => 'Request reminder',
                'category' => 'workforce',
                'scope' => 'company',
                'icon' => 'tabler-bell',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 7,
                'description' => 'Requests waiting for your decision for more than 48 hours.',
            ],
            'workforce.request_escalated' => [
                'label' => 'Request escalated',
                'category' => 'workforce',
                'scope' => 'company',
                'icon' => 'tabler-arrow-up-right',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 8,
                'description' => 'Requests left without answer for more than 96 hours.',
            ],
            // ─── ADR-869 — shift swaps (in-app; the colleague, then the managers, then both employees) ──
            'workforce.shift_swap_request' => [
                'label' => 'Shift swap request',
                'category' => 'workforce',
                'scope' => 'company',
                'icon' => 'tabler-arrows-exchange',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 3,
                'description' => 'A colleague offers to give or swap a shift with you.',
            ],
            'workforce.shift_swap_to_approve' => [
                'label' => 'Shift swap to approve',
                'category' => 'workforce',
                'scope' => 'company',
                'icon' => 'tabler-inbox',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 4,
                'description' => 'Two employees agreed on a shift swap that waits for your decision.',
            ],
            'workforce.shift_swap_decided' => [
                'label' => 'Shift swap decided',
                'category' => 'workforce',
                'scope' => 'company',
                'icon' => 'tabler-calendar-check',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 5,
                'description' => 'The outcome of a shift swap you are part of.',
            ],
            // ADR-895 (Lot 5) — the employee receives the decision on his leave, day declaration or timesheet
            'workforce.request_decided' => [
                'label' => 'Request decided',
                'category' => 'workforce',
                'scope' => 'company',
                'icon' => 'tabler-inbox',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 6,
                'description' => 'The decision on your leave request, day declaration or timesheet.',
            ],
            // ADR-903 (P0 présence) — the presence incident cycle : reminder to the employee, alert to the manager, escalation
            'workforce.presence_reminder' => [
                'label' => 'Presence reminder', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-clock-exclamation',
                'severity' => 'warning', 'default_channels' => ['in_app'], 'sort_order' => 7,
                'description' => 'You were expected on your shift and no punch was recorded.',
            ],
            'workforce.presence_incident' => [
                'label' => 'Presence incident', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-user-exclamation',
                'severity' => 'warning', 'default_channels' => ['in_app'], 'sort_order' => 8,
                'description' => 'An employee of your perimeter is late, absent without punch, or forgot to clock out.',
            ],
            'workforce.presence_escalated' => [
                'label' => 'Presence incident escalated', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-alert-triangle',
                'severity' => 'critical', 'default_channels' => ['in_app'], 'sort_order' => 9,
                'description' => 'A presence incident has not been handled after the escalation delay.',
            ],
            // P0 présence — a justification sent by the employee, waiting for a decision
            'workforce.presence_justified' => [
                'label' => 'Presence justification', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-message-check',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 10,
                'description' => 'An employee justified a presence incident: a decision is expected.',
            ],
            // ADR-962.79 (D4) — professional incidents : the employee is told at once (he may answer) and of the qualification ;
            // the reviewers of a declaration and of each observation. Never the content in the notification.
            'workforce.work_incident_declared' => [
                'label' => 'Professional incident declared', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-file-alert',
                'severity' => 'warning', 'default_channels' => ['in_app'], 'sort_order' => 11,
                'description' => 'A professional incident concerning you was declared : you may send your observations.',
            ],
            'workforce.work_incident_qualified' => [
                'label' => 'Professional incident examined', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-file-check',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 12,
                'description' => 'A professional incident concerning you was examined.',
            ],
            'workforce.work_incident_to_review' => [
                'label' => 'Professional incident to examine', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-file-search',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 13,
                'description' => 'A professional incident was declared and waits for examination.',
            ],
            'workforce.work_incident_observation' => [
                'label' => 'Observations received', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-message-2',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 14,
                'description' => 'An employee sent observations on a professional incident.',
            ],
            // ADR-962.82 — discipline, content-free (never the grounds) ; displaying it is never a legal notification
            'workforce.discipline_convocation' => [
                'label' => 'Disciplinary convocation', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-gavel',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 15,
                'description' => 'A convocation to a prior interview was recorded for you.',
            ],
            'workforce.discipline_sanction_notified' => [
                'label' => 'Disciplinary sanction notified', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-gavel',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 16,
                'description' => 'A disciplinary sanction notified to you can be read in your space.',
            ],
            // ADR-962.83 — a notified sanction cancelled : neutral, the details in the employee's space
            'workforce.discipline_sanction_cancelled' => [
                'label' => 'Disciplinary sanction cancelled', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-gavel',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 17,
                'description' => 'A disciplinary sanction notified to you was cancelled.',
            ],
            // ADR-962.84 — repeated facts opened a preparatory case : to the managers, never to the employee
            'workforce.discipline_case_auto_opened' => [
                'label' => 'Disciplinary case to examine', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-gavel',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 18,
                'description' => 'Repeated facts opened a preparatory case : nothing is decided, a person examines it.',
            ],
            // ADR-910 R3 (GA-24/25) — an absence recorded by a manager / HR for the employee : neutral, never the nature
            'workforce.absence_recorded' => [
                'label' => 'Absence recorded', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-calendar-x',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 10, 'description' => 'An absence was recorded for you by your manager or HR.',
            ],
            // Finalisation 2 (ADR-908) — absence supporting documents (never naming a health reason)
            'workforce.absence_justification_expected' => [
                'label' => 'Supporting document expected', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-file-upload',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 11, 'description' => 'A supporting document is expected for one of your absences.',
            ],
            'workforce.absence_justification_reminder' => [
                'label' => 'Supporting document reminder', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-clock-exclamation',
                'severity' => 'warning', 'default_channels' => ['in_app'], 'sort_order' => 12, 'description' => 'The deadline to send a supporting document is close.',
            ],
            'workforce.absence_justification_late' => [
                'label' => 'Supporting document late', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-alert-triangle',
                'severity' => 'warning', 'default_channels' => ['in_app'], 'sort_order' => 13, 'description' => 'A supporting document was not received before its deadline.',
            ],
            'workforce.absence_justification_received' => [
                'label' => 'Supporting document received', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-file-check',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 14, 'description' => 'An employee sent a supporting document: a review is expected.',
            ],
            'workforce.leave_accrual_to_regularise' => [ // ADR-965.1 — months not acquired while the leave module was off
                'label' => 'Leave accrual to regularise', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-calendar-exclamation',
                'severity' => 'warning', 'default_channels' => ['in_app'], 'sort_order' => 16, 'description' => 'Some months of paid-leave accrual were not credited: an HR review is required.',
            ],
            'workforce.absence_justification_decided' => [
                'label' => 'Supporting document reviewed', 'category' => 'workforce', 'scope' => 'company', 'icon' => 'tabler-checks',
                'severity' => 'info', 'default_channels' => ['in_app'], 'sort_order' => 15, 'description' => 'Your supporting document was reviewed.',
            ],
            // ─── Billing topics ──────────────────────────────────────
            'billing.payment_failed' => [
                'label' => 'Payment Failed',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-credit-card-off',
                'severity' => 'error',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 1,
                'description' => 'Notification when a payment attempt fails',
            ],
            'billing.invoice_due_soon' => [ // ADR-964.4
                'label' => 'Invoice Due Soon', 'category' => 'billing', 'scope' => 'company', 'icon' => 'tabler-calendar-due',
                'severity' => 'warning', 'default_channels' => ['in_app', 'email'], 'sort_order' => 2,
                'description' => 'Reminder a few days before an invoice you pay yourself is due',
            ],
            'billing.identity_incomplete' => [ // ADR-964.4
                'label' => 'Billing Identity Incomplete', 'category' => 'billing', 'scope' => 'company', 'icon' => 'tabler-id',
                'severity' => 'warning', 'default_channels' => ['in_app', 'email'], 'sort_order' => 2,
                'description' => 'During a trial, the billing address or e-mail of the first invoice is missing',
            ],
            'billing.invoice_created' => [
                'label' => 'Invoice Created',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-file-invoice',
                'severity' => 'info',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 2,
                'description' => 'Notification when a new invoice is generated',
            ],
            'billing.payment_received' => [
                // ADR-781 — CUSTOMER side (company owner) : its subscription invoice is paid. Key kept for
                // stored preferences ; wording is « payment made », never « payment received ».
                'label' => 'Payment Confirmed',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-receipt',
                'severity' => 'success',
                'default_channels' => ['in_app'],
                'sort_order' => 3,
                'description' => 'Confirmation that your subscription invoice has been paid',
            ],
            'billing.plan_changed' => [
                'label' => 'Plan Changed',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-switch-horizontal',
                'severity' => 'info',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 4,
                'description' => 'Notification when the subscription plan is changed',
            ],
            'billing.plan_change_payment_required' => [ // ADR-964.1 (D)
                'label' => 'Plan Change Awaiting Payment',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-credit-card',
                'severity' => 'warning',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 4,
                'description' => 'A scheduled plan upgrade waits for the payment of its supplement, or expired unpaid',
            ],
            'billing.price_change_scheduled' => [ // ADR-962.88
                'label' => 'Price Change Scheduled',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-receipt-2',
                'severity' => 'warning',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 4,
                'description' => 'Notice of a change of your contracted subscription price (or its cancellation)',
            ],
            'billing.trial_expiring' => [
                'label' => 'Trial Expiring',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-clock-exclamation',
                'severity' => 'warning',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 5,
                'description' => 'Notification when the trial period is about to expire',
            ],
            'billing.trial_started' => [
                'label' => 'Trial Started',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-clock-play',
                'severity' => 'success',
                'default_channels' => ['in_app'],
                'sort_order' => 6,
                'description' => 'Notification when a trial period begins',
            ],
            'billing.trial_converted' => [
                'label' => 'Trial Converted',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-clock-check',
                'severity' => 'success',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 7,
                'description' => 'Notification when a trial converts to a paid subscription',
            ],
            'billing.payment_method_expiring' => [
                'label' => 'Payment Method Expiring',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-credit-card-refund',
                'severity' => 'warning',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 8,
                'description' => 'Notification when a payment method is about to expire',
            ],
            'billing.account_suspended' => [
                'label' => 'Account Suspended',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-ban',
                'severity' => 'error',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 9,
                'description' => 'Notification when the account is suspended due to billing issues',
            ],
            // P4-b (D-P4-3) — end of contract and reversibility
            'billing.contract_ending' => [
                'label' => 'Contract Ending',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-calendar-x',
                'severity' => 'warning',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 9,
                'description' => 'Reminder before the end of a cancelled contract (30, 7 and 1 day before)',
            ],
            'billing.contract_ended' => [
                'label' => 'Contract Ended',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-file-export',
                'severity' => 'warning',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 9,
                'description' => 'The contract has ended : recovery deadline and final extraction offer',
            ],
            'billing.recovery_ending' => [
                'label' => 'Data Recovery Ending',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-hourglass-low',
                'severity' => 'error',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 9,
                'description' => 'Reminder before the data recovery period closes (7 and 1 day before)',
            ],
            'billing.addon_activated' => [
                'label' => 'Add-on Activated',
                'category' => 'billing',
                'scope' => 'company',
                'icon' => 'tabler-puzzle',
                'severity' => 'success',
                'default_channels' => ['in_app'],
                'sort_order' => 10,
                'description' => 'Notification when an add-on module is activated',
            ],

            // ─── Members topics ──────────────────────────────────────
            'members.invited' => [
                'label' => 'Member Invited',
                'category' => 'members',
                'scope' => 'company',
                'icon' => 'tabler-user-plus',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 11,
                'description' => 'Notification when a new member is invited to the company',
            ],
            'members.joined' => [
                'label' => 'Member Joined',
                'category' => 'members',
                'scope' => 'company',
                'icon' => 'tabler-user-check',
                'severity' => 'success',
                'default_channels' => ['in_app'],
                'sort_order' => 12,
                'description' => 'Notification when an invited member joins the company',
            ],
            'members.removed' => [
                'label' => 'Member Removed',
                'category' => 'members',
                'scope' => 'company',
                'icon' => 'tabler-user-minus',
                'severity' => 'warning',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 13,
                'description' => 'Notification when a member is removed from the company',
            ],
            'members.role_changed' => [
                'label' => 'Role Changed',
                'category' => 'members',
                'scope' => 'company',
                'icon' => 'tabler-user-cog',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 14,
                'description' => 'Notification when a member\'s role is changed',
            ],

            // ─── Modules topics ──────────────────────────────────────
            'modules.activated' => [
                'label' => 'Module Activated',
                'category' => 'modules',
                'scope' => 'company',
                'icon' => 'tabler-plug-connected',
                'severity' => 'success',
                'default_channels' => ['in_app'],
                'sort_order' => 15,
                'description' => 'Notification when a module is activated for the company',
            ],
            'modules.lifecycle_failed' => [ // P3-d — a scheduled activation / deactivation that did not take place
                'label' => 'Scheduled change not applied',
                'category' => 'modules',
                'scope' => 'company',
                'icon' => 'tabler-calendar-x',
                'severity' => 'warning',
                'default_channels' => ['in_app'],
                'sort_order' => 17,
                'description' => 'A scheduled activation or deactivation of a feature could not be applied: nothing changed.',
            ],
            'modules.deactivated' => [
                'label' => 'Module Deactivated',
                'category' => 'modules',
                'scope' => 'company',
                'icon' => 'tabler-plug-connected-x',
                'severity' => 'warning',
                'default_channels' => ['in_app'],
                'sort_order' => 16,
                'description' => 'Notification when a module is deactivated for the company',
            ],

            // ─── Documents topics (ADR-385) ──────────────────────────
            'documents.expiring_soon' => [
                'label' => 'Document Expiring Soon',
                'category' => 'documents',
                'scope' => 'company',
                'icon' => 'tabler-file-alert',
                'severity' => 'warning',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 17,
                'description' => 'Notification when a document is about to expire (within 30 days)',
            ],
            'documents.expired' => [
                'label' => 'Document Expired',
                'category' => 'documents',
                'scope' => 'company',
                'icon' => 'tabler-file-x',
                'severity' => 'error',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 18,
                'description' => 'Notification when a document has expired and needs renewal',
            ],
            'documents.submitted' => [
                'label' => 'Document Submitted',
                'category' => 'documents',
                'scope' => 'company',
                'icon' => 'tabler-file-upload',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 19,
                'description' => 'Notification when a member submits a document for review',
            ],
            'documents.request_new' => [
                'label' => 'Document Requested',
                'category' => 'documents',
                'scope' => 'company',
                'icon' => 'tabler-file-plus',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 20,
                'description' => 'Notification when a document is requested from a member',
            ],

            'documents.reviewed' => [
                'label' => 'Document Reviewed',
                'category' => 'documents',
                'scope' => 'company',
                'icon' => 'tabler-file-check',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 21,
                'description' => 'Notification when a submitted document has been approved or rejected',
            ],
            'documents.request_cancelled' => [
                'label' => 'Document Request Cancelled',
                'category' => 'documents',
                'scope' => 'company',
                'icon' => 'tabler-file-x',
                'severity' => 'warning',
                'default_channels' => ['in_app'],
                'sort_order' => 22,
                'description' => 'Notification when a pending document request is cancelled',
            ],
            'documents.ai_analyzed' => [
                'label' => 'Document AI Analysis Complete',
                'category' => 'documents',
                'scope' => 'company',
                'icon' => 'tabler-robot',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 23,
                'description' => 'Notification when AI analysis of a member document is complete (no auto-reject)',
            ],

            // ─── Security topics ─────────────────────────────────────
            'security.alert' => [
                'label' => 'Security Alert',
                'category' => 'security',
                'scope' => 'both',
                'icon' => 'tabler-shield-exclamation',
                'severity' => 'error',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 17,
                'description' => 'Notification when a security alert is raised',
            ],

            // ─── Platform-scoped topics (admin SaaS) ───────────────────
            'platform.new_subscription' => [
                'label' => 'New Subscription',
                'category' => 'billing',
                'scope' => 'platform',
                'icon' => 'tabler-user-plus',
                'severity' => 'success',
                'default_channels' => ['in_app'],
                'sort_order' => 20,
                'description' => 'Notification when a company subscribes to a plan',
            ],
            'platform.plan_changed' => [
                'label' => 'Plan Changed (Admin)',
                'category' => 'billing',
                'scope' => 'platform',
                'icon' => 'tabler-switch-horizontal',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 21,
                'description' => 'Notification when a company changes plan (upgrade/downgrade)',
            ],
            'platform.cancellation_requested' => [
                'label' => 'Cancellation Requested',
                'category' => 'billing',
                'scope' => 'platform',
                'icon' => 'tabler-x',
                'severity' => 'warning',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 22,
                'description' => 'Notification when a company requests cancellation',
            ],
            // ADR-781 — SELLER side : a customer company's payment has been collected.
            'platform.payment_collected' => [
                'label' => 'Payment Collected (Admin)',
                'category' => 'billing',
                'scope' => 'platform',
                'icon' => 'tabler-cash',
                'severity' => 'success',
                'default_channels' => ['in_app'],
                'sort_order' => 22,
                'description' => 'Notification when a customer company payment is collected',
            ],
            'platform.payment_failed_alert' => [
                'label' => 'Payment Failed (Admin)',
                'category' => 'billing',
                'scope' => 'platform',
                'icon' => 'tabler-credit-card-off',
                'severity' => 'error',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 23,
                'description' => 'Notification when a company payment fails (admin visibility)',
            ],
            'platform.new_company_registered' => [
                'label' => 'New Company Registered',
                'category' => 'system',
                'scope' => 'platform',
                'icon' => 'tabler-building-plus',
                'severity' => 'success',
                'default_channels' => ['in_app'],
                'sort_order' => 24,
                'description' => 'Notification when a new company registers on the platform',
            ],
            'platform.trial_expired' => [
                'label' => 'Trial Expired',
                'category' => 'billing',
                'scope' => 'platform',
                'icon' => 'tabler-clock-x',
                'severity' => 'warning',
                'default_channels' => ['in_app'],
                'sort_order' => 25,
                'description' => 'Notification when a company trial period expires without conversion',
            ],
            'platform.account_suspended' => [
                'label' => 'Account Suspended (Admin)',
                'category' => 'billing',
                'scope' => 'platform',
                'icon' => 'tabler-ban',
                'severity' => 'error',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 26,
                'description' => 'Notification when a company account is suspended',
            ],

            // ─── Scheduler topics ──────────────────────────────────────
            'platform.scheduler_task_failed' => [
                'label' => 'Scheduler Task Failed',
                'description' => 'A scheduled automation task has failed',
                'category' => 'system',
                'icon' => 'tabler-alert-triangle',
                'severity' => 'critical',
                'default_channels' => ['in_app'],
                'scope' => 'platform',
                'is_active' => true,
                'sort_order' => 900,
            ],

            // ─── Support topics ─────────────────────────────────────
            'support.ticket_created' => [
                'label' => 'New Support Ticket',
                'category' => 'support',
                'scope' => 'platform',
                'icon' => 'tabler-ticket',
                'severity' => 'info',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 30,
                'description' => 'Notification when a company creates a new support ticket',
            ],
            'support.ticket_replied' => [
                'label' => 'Support Ticket Reply',
                'category' => 'support',
                'scope' => 'both',
                'icon' => 'tabler-message-reply',
                'severity' => 'info',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 31,
                'description' => 'Notification when a reply is posted on a support ticket',
            ],
            'support.ticket_resolved' => [
                'label' => 'Support Ticket Resolved',
                'category' => 'support',
                'scope' => 'company',
                'icon' => 'tabler-circle-check',
                'severity' => 'success',
                'default_channels' => ['in_app', 'email'],
                'sort_order' => 32,
                'description' => 'Notification when a support ticket is marked as resolved',
            ],
            'support.ticket_assigned' => [
                'label' => 'Support Ticket Assigned',
                'category' => 'support',
                'scope' => 'platform',
                'icon' => 'tabler-user-check',
                'severity' => 'info',
                'default_channels' => ['in_app'],
                'sort_order' => 33,
                'description' => 'Notification when a support ticket is assigned to an admin',
            ],
        ]);
    }
}
