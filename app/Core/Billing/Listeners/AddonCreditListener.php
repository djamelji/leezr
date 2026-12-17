<?php

namespace App\Core\Billing\Listeners;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\WalletLedger;
use App\Core\Events\ModuleDisabled;
use Illuminate\Support\Facades\Log;

/**
 * ADR-341: Deactivates addon subscription when a paid module is disabled.
 *
 * Deactivation timing depends on PlatformBillingPolicy:
 *   - 'immediate' → deactivated_at = now() + prorated credit to wallet
 *   - 'end_of_period' → deactivated_at = activated_at + interval (grace period, no credit)
 */
class AddonCreditListener
{
    public function handle(ModuleDisabled $event): void
    {
        try {
            $this->process($event);
        } catch (\Throwable $e) {
            Log::error('[addon-credit] Failed to process addon deactivation', [
                'company_id' => $event->company->id,
                'module_key' => $event->moduleKey,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function process(ModuleDisabled $event): void
    {
        $addon = CompanyAddonSubscription::where('company_id', $event->company->id)
            ->where('module_key', $event->moduleKey)
            ->whereNull('deactivated_at')
            ->first();

        if (! $addon) {
            return;
        }

        $timing = PlatformBillingPolicy::instance()->addon_deactivation_timing ?? 'end_of_period';

        if ($timing === 'end_of_period' && $addon->activated_at) {
            // P3-a — the date the add-on is paid until : the current subscription period (add-ons are billed with it,
            // ADR-952), not activated_at + interval, which is already past after the first period
            $deactivateAt = \App\Core\Modules\ModuleLifecycle::paidThrough($event->company, $event->moduleKey);

            if ($deactivateAt && $deactivateAt->gt(now())) {
                // BILL-SEAT-01 (ruling 2026-12-17) : the seats of the contractual period are billed before the grace starts
                \App\Core\Billing\SeatBilling::settleBeforeGrace($event->company, [$event->moduleKey]);
                $addon->update(['deactivated_at' => $deactivateAt]);

                Log::channel('billing')->info('Addon deactivation scheduled (end_of_period)', [
                    'company_id' => $event->company->id,
                    'module_key' => $event->moduleKey,
                    'deactivated_at' => $deactivateAt->toDateString(),
                ]);

                return;
            }
        }

        // Immediate deactivation — credit prorated amount to wallet. P3-a : from the financial proofs (the add-on line
        // invoiced for the running period, the share collected, the days left), never activated_at + interval
        $credit = \App\Core\Billing\AddonDeactivationCredit::compute($event->company, $event->moduleKey);
        $creditCents = $credit['cents'];
        $addon->update(['deactivated_at' => now()]);

        if ($creditCents > 0) {
            WalletLedger::ensureWallet($event->company);
            WalletLedger::credit(
                company: $event->company,
                amount: $creditCents,
                sourceType: 'addon_prorated_credit',
                description: "Prorated credit for {$event->moduleKey} addon deactivation",
                idempotencyKey: $credit['idempotency_key'], // the paid line : never credited twice
                metadata: ['invoice_id' => $credit['invoice_id'], 'invoice_line_id' => $credit['line_id'], 'collected_ratio' => $credit['collected_ratio']],
            );

            Log::channel('billing')->info('Addon deactivated immediately with prorated credit', [
                'company_id' => $event->company->id,
                'module_key' => $event->moduleKey,
                'credit_cents' => $creditCents,
            ]);
        } else {
            Log::channel('billing')->info('Addon deactivated immediately (no credit due)', [
                'company_id' => $event->company->id,
                'module_key' => $event->moduleKey,
            ]);
        }
    }
}
