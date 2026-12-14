<?php

namespace App\Core\Billing\Closure;

use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * P4-a — the end of contract engine (D-P4-1, D-P4-2).
 *
 * A closure opens ONLY for a subscription cancelled at the end of its paid period (journal reason end_of_period) : a
 * suspension for non-payment (dunning) is another path and never opens one. Its deadline is frozen when it opens.
 * The phase is decided LIVE from the deadline stored on the company row (no query for a company under contract) :
 *  - null      : no contract end in force (or a valid subscription reopened it) ;
 *  - recovery  : contract ended, window running — the existing restricted mode (reads, billing, extraction) ;
 *  - closed    : window over — only invoices, payments, support and the handover of archives already requested remain.
 * Cancellations recorded before P4 open nothing (no retroactive change) : the daily catch-up only looks back CATCH_UP_DAYS.
 */
class ContractClosureService
{
    public const CATCH_UP_DAYS = 3;

    public static function windowDays(Company $company): int
    {
        $days = $company->market?->recovery_window_days;

        return max(1, (int) ($days ?? config('company_lifecycle.closure.recovery_window_days', 30)));
    }

    /** Opens the closure of a subscription just ended at the end of its period. Idempotent (one per subscription). */
    public static function openFor(Subscription $sub): ?ContractClosure
    {
        if ($sub->status !== 'cancelled' || ! ($company = $sub->company()->with('market')->first())) {
            return null;
        }

        return DB::transaction(function () use ($sub, $company) {
            $existing = ContractClosure::where('subscription_id', $sub->id)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }
            $end = $sub->current_period_end && $sub->current_period_end->lte(now()) ? $sub->current_period_end->copy() : now();
            $days = self::windowDays($company);
            $closure = ContractClosure::create([
                'company_id' => $company->id, 'subscription_id' => $sub->id, 'ended_at' => $end, 'window_days' => $days,
                'recovery_until' => $end->copy()->addDays($days), 'state' => ContractClosure::RECOVERY,
            ]);
            $company->forceFill(['contract_recovery_until' => $closure->recovery_until])->save();
            Log::channel('billing')->info('[closure] contract ended, recovery window opened', [
                'company_id' => $company->id, 'subscription_id' => $sub->id, 'recovery_until' => $closure->recovery_until->toIso8601String(),
            ]);

            return $closure;
        });
    }

    /** 'recovery' | 'closed' | null, decided now from the frozen deadline ; a valid subscription reopens on the spot. */
    public static function phase(Company $company): ?string
    {
        $until = $company->contract_recovery_until;
        if ($until === null) {
            return null;
        }
        if ($company->hasBusinessAccess()) {
            self::reopen($company);

            return null;
        }

        return now()->lt($until) ? ContractClosure::RECOVERY : ContractClosure::CLOSED;
    }

    /** D-P4-2 — operational automations stop at the end of the contract (window running or over). */
    public static function pausesOperations(Company|int|null $company): bool
    {
        $company = is_int($company) ? Company::find($company) : $company;

        return $company !== null && self::phase($company) !== null;
    }

    /** The closure in force (recovery or closed), or null. */
    public static function currentFor(Company $company): ?ContractClosure
    {
        if (self::phase($company) === null) {
            return null;
        }

        return ContractClosure::where('company_id', $company->id)->where('state', '!=', ContractClosure::REOPENED)->latest('id')->first();
    }

    public static function reopen(Company $company): void
    {
        $ids = DB::transaction(function () use ($company) {
            $open = ContractClosure::where('company_id', $company->id)->where('state', '!=', ContractClosure::REOPENED)->pluck('id');
            ContractClosure::whereIn('id', $open)->update(['state' => ContractClosure::REOPENED, 'reopened_at' => now()]);
            $company->forceFill(['contract_recovery_until' => null])->save();

            return $open;
        });
        foreach ($ids as $id) { // P4-b : the end-of-contract notices no longer apply
            \App\Core\Notifications\NotificationDispatcher::resolveByEntity('contract-closure:'.$id);
        }
    }

    /**
     * Daily, idempotent : opens a closure missed by the renewal (recent end-of-period cancellations only), records the
     * windows that are over and the contracts reopened by a valid subscription.
     *
     * @return array{opened: int, closed: int, reopened: int}
     */
    public static function reconcile(?Carbon $now = null): array
    {
        $now ??= now();
        $stats = ['opened' => 0, 'closed' => 0, 'reopened' => 0];

        $missed = DB::table('subscription_lifecycle_events')->where('event', 'cancelled')->where('reason', 'end_of_period')
            ->where('occurred_at', '>=', $now->copy()->subDays(self::CATCH_UP_DAYS))
            ->whereNotExists(fn ($q) => $q->from('company_contract_closures')->whereColumn('company_contract_closures.subscription_id', 'subscription_lifecycle_events.subscription_id'))
            ->pluck('subscription_id')->unique();
        foreach (Subscription::whereIn('id', $missed)->get() as $sub) {
            if (! $sub->company?->hasBusinessAccess() && self::openFor($sub)) {
                $stats['opened']++;
            }
        }

        foreach (ContractClosure::whereIn('state', [ContractClosure::RECOVERY, ContractClosure::CLOSED])->with('company')->get() as $closure) {
            $company = $closure->company;
            if (! $company || $company->contract_recovery_until === null || $company->hasBusinessAccess()) {
                if ($company) {
                    self::reopen($company);
                }
                $stats['reopened']++;

                continue;
            }
            if ($closure->state === ContractClosure::RECOVERY && $closure->recovery_until->lte($now)) {
                $closure->update(['state' => ContractClosure::CLOSED, 'closed_at' => $now]);
                $stats['closed']++;
            }
        }

        return $stats;
    }
}
