<?php

namespace App\Modules\Platform\LiveCockpit\Live;

use App\Core\Alerts\PlatformAlert;
use App\Core\Billing\Invoice;
use App\Core\Billing\Payment;
use App\Core\Billing\Subscription;
use App\Core\Billing\SubscriptionLifecycle;
use App\Core\Devices\Models\Device;
use App\Core\Live\Platform\PlatformLiveEvents;
use App\Core\Models\Company;
use App\Core\Security\SecurityAlert;

/**
 * LC-2 (ADR-967.10) — the business facts the Live Cockpit reacts to, captured from MODEL HOOKS registered by this
 * module : Billing, Companies and Devices never depend on the cockpit (DM-0 §3.6 ; LC-2 audit §4). Model `saved` /
 * `created` hooks run inside the caller's transaction, so the journal row is written by the same commit as the fact
 * (transactional capture) and vanishes with a rollback.
 *
 * A business FACT is not a value change : two payments are two facts, even if an aggregate has not moved yet.
 * Payloads carry no personal data and no company name ; amounts only on facts readable with `view_billing`.
 */
final class CockpitLiveSources
{
    // metrics invalidated by each family of facts (CockpitMetricCache::forget)
    public const PAYMENT_METRICS = ['billing.collected_30d', 'billing.collected_month', 'billing.receivables', 'billing.unpaid', 'billing.failed_payments_7d', 'billing.refunds_30d'];

    public const INVOICE_METRICS = ['billing.invoiced_30d', 'billing.receivables', 'billing.unpaid'];

    public const SUBSCRIPTION_METRICS = ['billing.mrr', 'billing.arr', 'subscriptions.active', 'subscriptions.past_due', 'subscriptions.churn_30d', 'trials.in_progress', 'trials.ending_7d', 'trials.conversion_rate', 'companies.paying'];

    public const COMPANY_METRICS = ['companies.total', 'companies.by_status', 'companies.active', 'companies.suspended', 'companies.new_7d', 'companies.new_30d', 'signups.completed_30d', 'signups.activated_30d'];

    public const DEVICE_METRICS = ['devices.total', 'devices.online', 'devices.unstable', 'devices.offline', 'devices.suspended'];

    public const ALERT_METRICS = ['system.alerts_active', 'system.alerts_critical'];

    public static function register(): void
    {
        Payment::saved(static function (Payment $p): void {
            if (! $p->wasRecentlyCreated && ! $p->wasChanged('status')) {
                return;
            }
            match ($p->status) {
                'succeeded' => PlatformLiveEvents::record('payment.succeeded', "payment:{$p->id}:succeeded", 'celebration', 'view_billing', self::PAYMENT_METRICS,
                    ['amount_cents' => (int) $p->amount, 'currency' => strtoupper((string) $p->currency)]),
                'failed' => PlatformLiveEvents::record('payment.failed', "payment:{$p->id}:failed", 'warning', 'view_billing', self::PAYMENT_METRICS),
                'refunded', 'partially_refunded' => PlatformLiveEvents::record('payment.refunded', "payment:{$p->id}:{$p->status}", 'info', 'view_billing', self::PAYMENT_METRICS),
                default => null,
            };
        });

        Invoice::saved(static function (Invoice $i): void {
            if ($i->finalized_at !== null && ($i->wasRecentlyCreated || $i->wasChanged('finalized_at'))) {
                PlatformLiveEvents::record('invoice.issued', "invoice:{$i->id}:issued", 'info', 'view_billing', self::INVOICE_METRICS);
            }
            if ($i->wasChanged('status') && in_array($i->status, ['void', 'voided'], true)) {
                PlatformLiveEvents::record('invoice.voided', "invoice:{$i->id}:voided", 'info', 'view_billing', self::INVOICE_METRICS);
            }
        });

        // the same transitions as the canonical lifecycle journal (ADR-968.2), read from the model, without depending on it
        Subscription::created(static fn (Subscription $s) => self::subscription($s, null, $s->status));
        Subscription::updated(static function (Subscription $s): void {
            if ($s->wasChanged('status')) {
                self::subscription($s, $s->getOriginal('status'), $s->status);
            }
        });

        Company::created(static fn (Company $c) => PlatformLiveEvents::record('company.created', "company:{$c->id}:created", 'celebration', 'view_companies', self::COMPANY_METRICS));
        Company::updated(static function (Company $c): void {
            if ($c->wasChanged('status')) {
                PlatformLiveEvents::record('company.status_changed', "company:{$c->id}:status:{$c->status}:".now()->format('YmdHisv'), 'info', 'view_companies', self::COMPANY_METRICS,
                    ['status' => (string) $c->status]);
            }
        });

        // significant incidents and their resolution (critical or warning) — never info noise
        PlatformAlert::saved(static function (PlatformAlert $a): void {
            if (! in_array($a->severity, ['critical', 'warning'], true)) {
                return;
            }
            if ($a->wasRecentlyCreated || ($a->wasChanged('status') && $a->status === 'active')) {
                PlatformLiveEvents::record('incident.opened', "alert:{$a->id}:opened:".now()->format('YmdHisv'), $a->severity === 'critical' ? 'critical' : 'warning', 'view_alerts', self::ALERT_METRICS,
                    ['severity' => $a->severity]);
            } elseif ($a->wasChanged('status') && $a->status === 'resolved') {
                PlatformLiveEvents::record('incident.resolved', "alert:{$a->id}:resolved:".now()->format('YmdHisv'), 'success', 'view_alerts', self::ALERT_METRICS,
                    ['severity' => $a->severity]);
            }
        });

        // devices : paired, lifecycle, and availability (the presence supervision raises / resolves device.offline)
        Device::saved(static function (Device $d): void {
            if ($d->wasChanged('status') || $d->wasRecentlyCreated) {
                PlatformLiveEvents::record('device.'.$d->status, "device:{$d->public_id}:{$d->status}:".now()->format('YmdHisv'), 'info', 'view_devices', self::DEVICE_METRICS);
            }
            // the screen itself : content, application, suspension or revocation → it reads /me again at once (signal only)
            if (! $d->wasRecentlyCreated && ($d->wasChanged('status') || $d->wasChanged('config_version'))) {
                \Illuminate\Support\Facades\DB::afterCommit(fn () => app(CockpitLiveDispatch::class)->deviceChanged($d));
            }
        });
        SecurityAlert::saved(static function (SecurityAlert $a): void {
            if ($a->alert_type !== 'device.offline' || (! $a->wasRecentlyCreated && ! $a->wasChanged('status'))) {
                return;
            }
            $back = ! $a->wasRecentlyCreated && $a->status === 'resolved';
            PlatformLiveEvents::record($back ? 'device.reconnected' : 'device.unreachable', "security_alert:{$a->id}:".($back ? 'resolved' : 'opened'),
                $back ? 'success' : 'warning', 'view_devices', self::DEVICE_METRICS);
        });
    }

    private static function subscription(Subscription $s, ?string $from, ?string $to): void
    {
        if (SubscriptionLifecycle::currentReason() === 'superseded') {
            return; // a plan change closing the previous row is not a churn (ADR-968)
        }
        [$type, $priority] = match (true) {
            $to === 'active' && $from === 'trialing' => ['trial.converted', 'celebration'],
            $to === 'active' && in_array($from, [null, 'pending', 'pending_payment'], true) => ['subscription.activated', 'celebration'],
            $to === 'active' && $from === 'past_due' => ['subscription.recovered', 'success'],
            $to === 'trialing' => ['trial.started', 'info'],
            $to === 'past_due' => ['subscription.past_due', 'warning'],
            $to === 'cancelled' => ['subscription.cancelled', 'warning'],
            default => [null, null],
        };
        if ($type !== null) {
            // a transition can legitimately recur (past_due → active twice) : the instant is part of the fact
            PlatformLiveEvents::record($type, "subscription:{$s->id}:{$type}:".($from ?? 'new').':'.now()->format('YmdHisv'), $priority, 'view_billing', self::SUBSCRIPTION_METRICS);
        }
    }
}
