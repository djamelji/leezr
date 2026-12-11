<?php

namespace App\Modules\Platform\Plans\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Billing\ContractedPriceEvidence;
use App\Core\Billing\PeriodBounds;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Notifications\NotificationDispatcher;
use App\Notifications\Billing\PriceChangeScheduled;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Explicit, audited tariff MIGRATION of selected subscriptions (ADR-588), made collective and safe by billing audit
 * lot 3C (ADR-962.88). Never triggered by a public price change (that only affects NEW subscriptions : the historical
 * contracted price is kept by default).
 *
 *  - Eligibility : only current subscriptions whose contracted price is RELIABLE. Unconfirmed prices (contradicted or
 *    indeterminable evidence), non-current subscriptions and subscriptions already carrying a scheduled migration are
 *    EXCLUDED with their reason (shown in the preview) — never one-by-one review, never two concurrent migrations.
 *  - Notice : an INCREASE never applies immediately nor retroactively ; it applies at the first renewal on/after
 *    max(requested date, today + notice days) (PlatformBillingPolicy::price_change_notice_days, default 30). A decrease
 *    may apply immediately.
 *  - Notification : each scheduled company is notified (in-app + e-mail, topic billing.price_change_scheduled) ; the
 *    result is recorded on the schedule. An increase never applies while its notification has not gone out (the renewal
 *    retries it and restarts the notice from it).
 *  - Lifecycle : preview (no write) → schedule (+ notification) → renewal applies → or cancel before it applies.
 *  - Preview has NO financial effect. Apply is atomic (stale-preview guard, ADR-590), idempotent and audited.
 */
class MigrateSubscriptionPriceUseCase
{
    private const CURRENT_STATUSES = ['active', 'trialing', 'past_due', 'suspended'];

    public static function noticeDays(): int
    {
        return max(0, (int) (PlatformBillingPolicy::instance()->price_change_notice_days ?? 30));
    }

    /** Why a subscription cannot take part in a migration to this price ; null when eligible. */
    public static function exclusion(Subscription $s, int $newPriceCents): ?array
    {
        if (! $s->is_current || ! in_array($s->status, self::CURRENT_STATUSES, true)) {
            return ['reason' => 'not_current'];
        }
        if (! $s->hasReliableContractedPrice()) {
            return ['reason' => 'price_not_confirmed', 'evidence' => ContractedPriceEvidence::evaluate($s)['reason']];
        }
        if (! empty($s->metadata['scheduled_price_migration'])) {
            return ['reason' => 'migration_already_scheduled'];
        }
        if ((int) $s->contractedPlanPriceCents() === $newPriceCents) {
            return ['reason' => 'already_at_target'];
        }

        return null;
    }

    /** The date from which the new price may apply : an increase waits for the notice, never earlier than requested. */
    public static function effectiveAt(int $currentCents, int $newPriceCents, ?Carbon $requested, ?Carbon $notifiedAt = null): Carbon
    {
        $requested = ($requested ?: now())->copy();
        if ($newPriceCents <= $currentCents) {
            return $requested;
        }
        $noticeEnd = ($notifiedAt ?: now())->copy()->addDays(self::noticeDays());

        return $requested->gt($noticeEnd) ? $requested : $noticeEnd;
    }

    /** The first renewal date on/after $effectiveAt (the renewal applies a migration whose date has arrived). */
    public static function firstAppliedOn(Subscription $s, Carbon $effectiveAt): ?Carbon
    {
        if (! $s->current_period_end) {
            return null;
        }
        $b = PeriodBounds::fromLegacy($s->current_period_start ?? $s->current_period_end, $s->current_period_end);
        $date = Carbon::parse($b->resolved && $b->endExclusive ? $b->endExclusive : $s->current_period_end);
        for ($guard = 0; $date->lt($effectiveAt) && $guard < 240; $guard++) {
            $date = $s->interval === 'yearly' ? $date->copy()->addYearNoOverflow() : $date->copy()->addMonthNoOverflow();
        }

        return $date;
    }

    /**
     * Read-only preview — eligible lines (current → new, delta, dates), exclusions with their reasons, totals per
     * currency, notice. No writes.
     *
     * @param  array<int>  $subscriptionIds
     */
    public function preview(array $subscriptionIds, int $newPriceCents, string $timing = 'at_renewal', ?Carbon $effectiveAt = null): array
    {
        $subs = Subscription::whereIn('id', $subscriptionIds)->with('company.market')->get();
        $lines = [];
        $excluded = [];
        $byCur = [];
        $basis = [];
        $increase = false;
        foreach ($subs as $s) {
            $cur = $s->company?->market?->currency ?? 'EUR';
            $current = (int) ($s->contractedPlanPriceCents() ?? 0);
            $basis[$s->id] = $current; // concurrency basis (ADR-590) : apply() re-checks it
            if ($x = self::exclusion($s, $newPriceCents)) {
                $excluded[] = ['subscription_id' => $s->id, 'company_id' => $s->company_id, 'company' => $s->company?->name] + $x;

                continue;
            }
            $delta = $newPriceCents - $current;
            $increase = $increase || $delta > 0;
            $eff = $timing === 'immediate' && $delta <= 0 ? now() : self::effectiveAt($current, $newPriceCents, $effectiveAt);
            $lines[] = [
                'subscription_id' => $s->id, 'company_id' => $s->company_id, 'company' => $s->company?->name, 'currency' => $cur,
                'current_contracted_cents' => $current, 'new_cents' => $newPriceCents, 'delta_cents' => $delta,
                'effective_at' => $eff->toDateString(),
                'first_applied_on' => $timing === 'immediate' && $delta <= 0 ? now()->toDateString() : self::firstAppliedOn($s, $eff)?->toDateString(),
            ];
            $byCur[$cur] ??= ['currency' => $cur, 'count' => 0, 'total_delta_cents' => 0];
            $byCur[$cur]['count']++;
            $byCur[$cur]['total_delta_cents'] += $delta;
        }

        return [
            'lines' => $lines,
            'excluded' => $excluded,
            'excluded_by_reason' => collect($excluded)->countBy('reason')->all(),
            'by_currency' => array_values($byCur),
            'basis' => $basis,
            'notice_days' => self::noticeDays(),
            'notify_on' => now()->toDateString(),
            'immediate_allowed' => ! $increase,
        ];
    }

    /**
     * Apply the migration. Atomic, idempotent, audited ; excluded subscriptions are counted with their reason, never
     * changed. timing 'immediate' only for a decrease ; 'at_renewal' schedules it (applied by BillingRenewCommand).
     *
     * @param  array<int>  $subscriptionIds
     * @return array{migrated: int, scheduled: int, skipped: int, excluded: array<string,int>, notified: int, notify_failed: int}
     */
    public function apply(array $subscriptionIds, int $newPriceCents, string $timing = 'at_renewal', ?Carbon $effectiveAt = null, ?int $actorId = null, ?array $expected = null): array
    {
        if (! in_array($timing, ['immediate', 'at_renewal'], true)) {
            throw new \DomainException('Invalid migration timing.');
        }

        $scheduledIds = [];
        $stats = DB::transaction(function () use ($subscriptionIds, $newPriceCents, $timing, $effectiveAt, $actorId, $expected, &$scheduledIds) {
            $stats = ['migrated' => 0, 'scheduled' => 0, 'skipped' => 0, 'excluded' => [], 'notified' => 0, 'notify_failed' => 0];
            $subs = Subscription::whereIn('id', $subscriptionIds)->lockForUpdate()->get();

            // Concurrency guard (ADR-590): refuse a STALE preview — if any selected subscription's
            // contracted price changed since the preview, abort the whole operation (no silent apply).
            if ($expected !== null) {
                $conflicts = [];
                foreach ($subs as $s) {
                    if (array_key_exists($s->id, $expected) && (int) $expected[$s->id] !== (int) ($s->contractedPlanPriceCents() ?? 0)) {
                        $conflicts[] = $s->id;
                    }
                }
                if (! empty($conflicts)) {
                    throw new StalePreviewException($conflicts);
                }
            }

            // ADR-962.88 — an increase is never immediate (notice) : refuse the whole operation, nothing half-applied
            if ($timing === 'immediate' && $subs->contains(fn (Subscription $s) => ! self::exclusion($s, $newPriceCents) && $newPriceCents > (int) $s->contractedPlanPriceCents())) {
                throw new \DomainException(__('billing.price_increase_requires_notice', ['days' => self::noticeDays()]));
            }

            foreach ($subs as $s) {
                if ($x = self::exclusion($s, $newPriceCents)) {
                    $x['reason'] === 'already_at_target' ? $stats['skipped']++ : $stats['excluded'][$x['reason']] = ($stats['excluded'][$x['reason']] ?? 0) + 1;

                    continue;
                }
                $current = (int) $s->contractedPlanPriceCents();
                if ($timing === 'immediate') {
                    $s->plan_price_cents = $newPriceCents;
                    $s->plan_price_source = 'migrated'; // ADR-593: explicit admin migration → reliable
                    $s->save();
                    $stats['migrated']++;
                    $this->audit($s, 'subscription.price_migrated', $actorId, ['from_cents' => $current, 'to_cents' => $newPriceCents, 'timing' => 'immediate']);

                    continue;
                }
                $eff = self::effectiveAt($current, $newPriceCents, $effectiveAt);
                $meta = $s->metadata ?? [];
                $meta['scheduled_price_migration'] = [
                    'new_price_cents' => $newPriceCents, 'from_cents' => $current, 'effective_at' => $eff->toIso8601String(),
                    'scheduled_at' => now()->toIso8601String(), 'notice_days' => self::noticeDays(), 'notified_at' => null,
                ];
                $s->metadata = $meta;
                $s->save();
                $stats['scheduled']++;
                $scheduledIds[] = $s->id;
                $this->audit($s, 'subscription.price_migration_scheduled', $actorId, [
                    'from_cents' => $current, 'to_cents' => $newPriceCents, 'effective_at' => $eff->toDateString(),
                    'first_applied_on' => self::firstAppliedOn($s, $eff)?->toDateString(), 'notice_days' => self::noticeDays(), 'timing' => 'at_renewal',
                ]);
            }

            return $stats;
        });

        // Notifications after the commit (a mail failure never rolls the schedule back ; it is recorded and retried)
        foreach (Subscription::whereIn('id', $scheduledIds)->get() as $s) {
            self::notify($s, 'scheduled') ? $stats['notified']++ : $stats['notify_failed']++;
        }

        return $stats;
    }

    /**
     * Cancel scheduled migrations before they apply. Audited, the company is told. Idempotent.
     *
     * @param  array<int>  $subscriptionIds
     * @return array{cancelled: int, skipped: int}
     */
    public function cancel(array $subscriptionIds, ?int $actorId = null): array
    {
        $stats = ['cancelled' => 0, 'skipped' => 0];
        foreach ($subscriptionIds as $id) {
            $cancelled = DB::transaction(function () use ($id, $actorId) {
                $s = Subscription::whereKey($id)->lockForUpdate()->first();
                $scheduled = $s?->metadata['scheduled_price_migration'] ?? null;
                if (! $scheduled) {
                    return null;
                }
                $meta = $s->metadata;
                unset($meta['scheduled_price_migration']);
                $s->metadata = $meta ?: null;
                $s->save();
                $this->audit($s, 'subscription.price_migration_cancelled', $actorId, ['to_cents' => $scheduled['new_price_cents'] ?? null, 'effective_at' => $scheduled['effective_at'] ?? null]);

                return [$s, $scheduled];
            });
            if (! $cancelled) {
                $stats['skipped']++;

                continue;
            }
            $stats['cancelled']++;
            if (! empty($cancelled[1]['notified_at'])) {
                self::notify($cancelled[0], 'cancelled', $cancelled[1]); // tell only who was told
            }
        }

        return $stats;
    }

    /**
     * Notify the company owner (in-app + e-mail). For a schedule, records notified_at (or the failure) on it — an
     * increase never applies before it is notified. Returns true when sent.
     */
    public static function notify(Subscription $s, string $mode, ?array $scheduled = null): bool
    {
        $scheduled ??= $s->metadata['scheduled_price_migration'] ?? null;
        if (! $scheduled) {
            return false;
        }
        $company = $s->company;
        $owner = $company?->owner();
        $plan = \App\Core\Plans\PlanRegistry::definitions()[$s->plan_key]->name ?? $s->plan_key;
        $currency = $company?->market?->currency ?? 'EUR';
        $money = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' '.($currency === 'EUR' ? '€' : $currency).' HT';
        $from = $money((int) ($scheduled['from_cents'] ?? $s->contractedPlanPriceCents()));
        $to = $money((int) $scheduled['new_price_cents']);
        $on = self::firstAppliedOn($s, Carbon::parse($scheduled['effective_at']))?->locale('fr')->isoFormat('D MMMM YYYY');

        $sent = false;
        try {
            if ($owner) {
                NotificationDispatcher::send(
                    topicKey: 'billing.price_change_scheduled',
                    recipients: [$owner],
                    payload: ['plan_name' => $plan, 'current_price' => $from, 'new_price' => $to, 'date' => $on, 'mode' => $mode],
                    company: $company,
                    mailNotification: new PriceChangeScheduled($mode, $plan, $from, $to, $on),
                );
                $sent = true;
            }
        } catch (\Throwable $e) {
            Log::channel('billing')->warning('[price-migration] notification failed', ['subscription_id' => $s->id, 'error' => $e->getMessage()]);
        }

        if ($mode === 'scheduled') {
            $meta = $s->fresh()->metadata ?? [];
            if (isset($meta['scheduled_price_migration'])) {
                $meta['scheduled_price_migration'][$sent ? 'notified_at' : 'notify_failed_at'] = now()->toIso8601String();
                if (! $sent) {
                    $meta['scheduled_price_migration']['notify_failure_reason'] = $owner ? 'dispatch_failed' : 'no_owner';
                }
                $s->forceFill(['metadata' => $meta])->saveQuietly();
            }
        }

        return $sent;
    }

    private function audit(Subscription $s, string $action, ?int $actorId, array $metadata): void
    {
        app(AuditLogger::class)->logPlatform($action, 'subscription', (string) $s->id, [
            'severity' => 'warning',
            'actorId' => $actorId,
            'metadata' => array_merge(['company_id' => $s->company_id, 'plan_key' => $s->plan_key], $metadata),
        ]);
    }
}
