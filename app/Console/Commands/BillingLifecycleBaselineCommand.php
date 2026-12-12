<?php

namespace App\Console\Commands;

use App\Core\Billing\Subscription;
use App\Core\Billing\SubscriptionLifecycle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * ADR-968.2 — installs the lifecycle journal on existing data WITHOUT inventing history :
 *  - one « baseline » event per subscription that has none : its status at installation, dated now (source baseline) ;
 *  - the transitions the audit trail proves (subscription.superseded, subscription.cancel_executed), at their audit
 *    instant (source audit_backfill).
 * A churn or conversion window that starts before the baseline is reported « incomplete history » (BillingLifecycleMetrics).
 * Idempotent.
 */
class BillingLifecycleBaselineCommand extends Command
{
    protected $signature = 'billing:lifecycle-baseline {--dry-run}';

    protected $description = 'ADR-968.2 — baseline of the subscription lifecycle journal (current state + audited transitions)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        [$baseline, $backfilled] = [0, 0];

        $audited = DB::table('platform_audit_logs')->where('action', 'subscription.superseded')->where('target_type', 'subscription')->get(['target_id', 'metadata', 'created_at'])
            ->map(fn ($l) => ['id' => (int) $l->target_id, 'event' => 'superseded', 'meta' => json_decode((string) $l->metadata, true) ?: [], 'at' => $l->created_at])
            ->merge(DB::table('company_audit_logs')->where('action', 'subscription.cancel_executed')->where('target_type', 'subscription')->get(['target_id', 'metadata', 'created_at'])
                ->map(fn ($l) => ['id' => (int) $l->target_id, 'event' => 'cancelled', 'meta' => json_decode((string) $l->metadata, true) ?: [], 'at' => $l->created_at]));

        // platform-wide command (no company context) : the company is the subscription's own, never an input
        $subs = Subscription::withoutCompanyScope()->whereIn('id', $audited->pluck('id')->unique()->all())->get()->keyBy('id');
        foreach ($audited as $a) {
            $sub = $subs->get($a['id']);
            if (! $sub || DB::table('subscription_lifecycle_events')->where('subscription_id', $sub->id)->where('event', $a['event'])->where('source', 'audit_backfill')->exists()) {
                continue;
            }
            $backfilled++;
            if (! $dry) {
                SubscriptionLifecycle::because($a['event'] === 'superseded' ? 'superseded' : 'customer', fn () => SubscriptionLifecycle::record($sub, $a['event'],
                    $a['meta']['from_status'] ?? null, 'cancelled', array_intersect_key($a['meta'], array_flip(['replaced_by', 'reason', 'timing'])), 'audit_backfill', $a['at']));
            }
        }

        Subscription::withoutCompanyScope()->whereNotIn('id', DB::table('subscription_lifecycle_events')->where('source', '!=', 'audit_backfill')->select('subscription_id'))
            ->orderBy('id')->each(function (Subscription $s) use ($dry, &$baseline) {
                $baseline++;
                if (! $dry) {
                    SubscriptionLifecycle::record($s, 'baseline', null, $s->status, ['is_current' => (bool) $s->is_current, 'created_at' => (string) $s->created_at], 'baseline');
                }
            });

        $this->info(($dry ? '[DRY-RUN] ' : '')."baseline: $baseline · audited transitions: $backfilled");

        return self::SUCCESS;
    }
}
