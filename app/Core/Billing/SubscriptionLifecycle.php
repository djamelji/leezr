<?php

namespace App\Core\Billing;

use App\Core\Plans\Plan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ADR-968.2 — writes the canonical lifecycle journal of subscriptions (subscription_lifecycle_events). Recorded from ONE
 * place, the Subscription model events, so every path (checkout, renewal, dunning, cancellation, trial expiry, gateway,
 * regularisation) is covered ; the caller may name WHY with because() (dunning, end_of_period, customer_immediate…).
 *
 * Events : started · trial_started · converted (a trial reaches a paid active state) · trial_ended_unpaid (trial → past_due)
 * · trial_expired · trial_cancelled · cancelled (effective loss, with its reason) · superseded (replaced by another
 * subscription : a plan change or a checkout, never a loss) · expired · past_due · recovered (past_due → active) ·
 * suspended · reactivated (suspended → active) · activated (pending → active) · rejected · cancel_scheduled ·
 * cancel_unscheduled · plan_changed · status_changed (any other).
 */
final class SubscriptionLifecycle
{
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private static array $reasons = [];

    /** Run $fn with $reason (and its context) attached to every lifecycle event it causes. */
    public static function because(string $reason, callable $fn, array $context = []): mixed
    {
        self::$reasons[] = [$reason, $context];
        try {
            return $fn();
        } finally {
            array_pop(self::$reasons);
        }
    }

    public static function currentReason(): ?string
    {
        return self::$reasons === [] ? null : self::$reasons[array_key_last(self::$reasons)][0];
    }

    public static function created(Subscription $s): void
    {
        self::record($s, $s->status === 'trialing' ? 'trial_started' : 'started', null, $s->status);
    }

    public static function updated(Subscription $s): void
    {
        if ($s->wasChanged('status')) {
            $from = $s->getOriginal('status');
            $to = $s->status;
            self::record($s, self::eventFor($s, $from, $to), $from, $to);
        }
        if ($s->wasChanged('cancel_at_period_end') && ! $s->wasChanged('status')) {
            self::record($s, $s->cancel_at_period_end ? 'cancel_scheduled' : 'cancel_unscheduled', $s->status, $s->status);
        }
        if ($s->wasChanged('plan_key') && ! $s->wasChanged('status')) {
            self::record($s, 'plan_changed', $s->status, $s->status, ['from_plan' => $s->getOriginal('plan_key')]);
        }
    }

    private static function eventFor(Subscription $s, ?string $from, string $to): string
    {
        $reason = self::currentReason();

        return match (true) {
            $to === 'active' && ($from === 'trialing' || ($from === 'past_due' && self::wasTrial($s) && ! self::hasEvent($s, 'converted'))) => 'converted',
            $to === 'active' && $from === 'past_due' => 'recovered',
            $to === 'active' && $from === 'suspended' => 'reactivated',
            $to === 'active' && in_array($from, ['pending', 'pending_payment'], true) => 'activated',
            $to === 'trialing' => 'trial_started',
            $to === 'past_due' && $from === 'trialing' => 'trial_ended_unpaid',
            $to === 'cancelled' && $reason === 'superseded' => 'superseded',
            $to === 'cancelled' && $from === 'trialing' => 'trial_cancelled',
            $to === 'cancelled' => 'cancelled',
            $to === 'expired' && $from === 'trialing' => 'trial_expired',
            $to === 'expired' => 'expired',
            $to === 'past_due' => 'past_due',
            $to === 'suspended' => 'suspended',
            $to === 'rejected' => 'rejected',
            default => 'status_changed',
        };
    }

    private static function wasTrial(Subscription $s): bool
    {
        return $s->trial_ends_at !== null
            || DB::table('subscription_lifecycle_events')->where('subscription_id', $s->id)->whereIn('event', ['trial_started', 'trial_ended_unpaid'])->exists();
    }

    private static function hasEvent(Subscription $s, string $event): bool
    {
        return DB::table('subscription_lifecycle_events')->where('subscription_id', $s->id)->where('event', $event)->exists();
    }

    /** @param array<string, mixed> $metadata */
    public static function record(Subscription $s, string $event, ?string $from, ?string $to, array $metadata = [], string $source = 'live', $at = null): void
    {
        try {
            // ADR-969.2 — idempotent : a repeated or concurrent write of the same transition (two workers loading the same
            // state) is recorded once — a genuine new cycle always has an intermediate event in between
            if ($source === 'live' && ($last = DB::table('subscription_lifecycle_events')->where('subscription_id', $s->id)->orderByDesc('id')->first(['event', 'from_status', 'to_status']))
                && $last->event === $event && $last->from_status === $from && $last->to_status === $to) {
                return;
            }
            [$amount, $currency] = self::recurring($s);
            DB::table('subscription_lifecycle_events')->insert([
                'subscription_id' => $s->id, 'company_id' => $s->company_id, 'event' => $event, 'from_status' => $from, 'to_status' => $to,
                'reason' => self::currentReason(), 'plan_key' => $s->plan_key, 'interval' => $s->interval, 'monthly_amount_cents' => $amount, 'currency' => $currency,
                'source' => $source, 'metadata' => ($metadata += (self::$reasons === [] ? [] : self::$reasons[array_key_last(self::$reasons)][1])) === [] ? null : json_encode($metadata), 'occurred_at' => $at ?? now(), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // the journal must never break a billing transition ; a gap is visible in the logs
            Log::channel('billing')->error('subscription lifecycle event not recorded', ['subscription_id' => $s->id, 'event' => $event, 'error' => $e->getMessage()]);
        }
    }

    /** @return array{0: ?int, 1: ?string} the recurring monthly amount (HT, cents) and its currency, as the renewal bills it */
    private static function recurring(Subscription $s): array
    {
        $r = app(BillingMetricsCalculationService::class)->recurringForSubscription($s->loadMissing(['company.market', 'coupon']), Plan::all()->keyBy('key'),
            CompanyAddonSubscription::active()->where('company_id', $s->company_id)->get());

        return [$r['monthly'], $r['currency']];
    }
}
