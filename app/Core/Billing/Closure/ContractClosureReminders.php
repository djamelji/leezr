<?php

namespace App\Core\Billing\Closure;

use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Notifications\NotificationDispatcher;
use App\Notifications\Billing\ContractClosureNotice;
use Illuminate\Support\Facades\Log;

/**
 * P4-b (D-P4-3) — the notices of an end of contract, each sent ONCE (markers) and only while it is still true :
 *  - contract_ending  : J-30, J-7, J-1 before the end of a cancelled subscription (markers in its metadata ; undoing the
 *                       cancellation clears them and resolves the in-app notices — forgetCancellation) ;
 *  - contract_ended   : at the effective end, with the final extraction offer (generated only on the owner's confirmation) ;
 *  - recovery_ending  : J-7, J-1 before the recovery window closes.
 * A run that comes late sends only the NEAREST reminder due (never J-30 and J-7 together).
 */
class ContractClosureReminders
{
    public const LINK = '/company/billing/closure';

    /** @return array{ending: int, ended: int, recovery: int} */
    public static function run(): array
    {
        $stats = ['ending' => 0, 'ended' => 0, 'recovery' => 0];
        $endingDays = config('company_lifecycle.closure.ending_reminder_days', [30, 7, 1]);

        $due = Subscription::whereIn('status', ['active', 'trialing', 'past_due'])->where('is_current', 1)->where('cancel_at_period_end', true)
            ->whereNotNull('current_period_end')->where('current_period_end', '>', now())->where('current_period_end', '<=', now()->addDays(max($endingDays)))
            ->with('company.market')->get();
        foreach ($due as $sub) {
            $days = self::daysUntil($sub->current_period_end);
            $marks = $sub->metadata['closure_reminders'] ?? [];
            $threshold = self::nearest($endingDays, $days, $marks);
            if ($threshold === null || ! $sub->company) {
                continue;
            }
            $vars = ['date' => $sub->current_period_end->translatedFormat('j F Y'), 'days' => $days, 'window' => ContractClosureService::windowDays($sub->company)];
            if (self::send($sub->company, 'contract_ending', $vars, 'contract-ending:'.$sub->id)) {
                foreach ($endingDays as $d) {
                    if ($d >= $threshold) {
                        $marks['j'.$d] = now()->toIso8601String();
                    }
                }
                $sub->update(['metadata' => array_merge($sub->metadata ?? [], ['closure_reminders' => $marks])]);
                $stats['ending']++;
            }
        }

        $recoveryDays = config('company_lifecycle.closure.recovery_reminder_days', [7, 1]);
        foreach (ContractClosure::where('state', ContractClosure::RECOVERY)->where('recovery_until', '>', now())->with('company')->get() as $closure) {
            $company = $closure->company;
            if (! $company || ContractClosureService::phase($company) !== ContractClosure::RECOVERY) {
                continue;
            }
            $days = self::daysUntil($closure->recovery_until);
            $vars = ['date' => $closure->recovery_until->translatedFormat('j F Y'), 'days' => $days, 'window' => $closure->window_days];
            $entity = 'contract-closure:'.$closure->id;
            if (! $closure->reminded('ended')) {
                if (self::send($company, 'contract_ended', $vars, $entity)) {
                    $closure->markReminded('ended');
                    $stats['ended']++;
                }

                continue; // the end notice already says the deadline : the window reminders come on the next runs
            }
            $threshold = self::nearest($recoveryDays, $days, array_filter($closure->reminders ?? [], fn ($k) => str_starts_with($k, 'j'), ARRAY_FILTER_USE_KEY));
            if ($threshold !== null && self::send($company, 'recovery_ending', $vars, $entity)) {
                foreach ($recoveryDays as $d) {
                    if ($d >= $threshold) {
                        $closure->markReminded('j'.$d);
                    }
                }
                $stats['recovery']++;
            }
        }

        return $stats;
    }

    /** Undoing a cancellation : the reminders sent become obsolete, and a new cancellation reminds again from scratch. */
    public static function forgetCancellation(Subscription $sub): void
    {
        $meta = $sub->metadata ?? [];
        if (isset($meta['closure_reminders'])) {
            unset($meta['closure_reminders']);
            $sub->update(['metadata' => $meta]);
        }
        NotificationDispatcher::resolveByEntity('contract-ending:'.$sub->id);
    }

    /** The smallest threshold reached and not yet marked, if it is the nearest due (a late run never sends an older one). */
    private static function nearest(array $thresholds, int $days, array $marks): ?int
    {
        $reached = array_filter($thresholds, fn ($d) => $days <= $d);
        if ($reached === []) {
            return null;
        }
        $nearest = min($reached);

        return isset($marks['j'.$nearest]) ? null : $nearest;
    }

    private static function daysUntil($date): int
    {
        return max(1, (int) ceil(now()->diffInSeconds($date, false) / 86400));
    }

    private static function send(Company $company, string $kind, array $vars, string $entity): bool
    {
        $owner = $company->owner();
        if (! $owner) {
            return false;
        }
        try {
            NotificationDispatcher::send(
                topicKey: 'billing.'.$kind,
                recipients: [$owner],
                payload: $vars + ['link' => self::LINK],
                company: $company,
                mailNotification: new ContractClosureNotice($kind, $vars, self::LINK),
                entityKey: $entity,
            );

            return true;
        } catch (\Throwable $e) {
            Log::warning('[company-closures] notice not sent', ['company_id' => $company->id, 'kind' => $kind, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
