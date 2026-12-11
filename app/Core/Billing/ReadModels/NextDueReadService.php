<?php

namespace App\Core\Billing\ReadModels;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\ContractedPriceEvidence;
use App\Core\Billing\Invoice;
use App\Core\Billing\Payment;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\ScheduledDebit;
use App\Core\Billing\Subscription;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;

/**
 * ADR-962.50 (F3) — « Prochaine échéance » of a company, READ-ONLY, from the data Leezr already holds (no new table,
 * nothing computed that the engine would not do) :
 *  - the contractual due date (current_period_end ; trial end for a trial ; « ends » when cancelled at period end) ;
 *  - the contracted amount excl. tax (snapshot) + active options, and whether that price is proven (else the review reason) ;
 *  - the planned settlement : wallet first (when the policy applies it), then the default payment method — a SEPA debit
 *    is shown as planned only when a scheduled_debit row exists : a due date is never presented as a planned charge ;
 *  - the state with its exact reason, the last attempt (date, result, reference) and the next action.
 * Served under view_billing only (financial details are not widened to view_companies).
 */
final class NextDueReadService
{
    public static function forCompany(Company $company): array
    {
        // ADR-962.94 : the GOVERNING subscription (ADR-571) — the same one the Company screens and access read. A suspended /
        // cancelled one is no longer « current » : still shown, with its state.
        $sub = $company->governingSubscription();
        $currency = $company->market?->currency ?? 'EUR';

        if (! $sub) {
            return ['has_subscription' => false, 'currency' => $currency];
        }

        $meta = $sub->metadata ?? [];
        // ADR-962.94 : « proven » as the renewal decides it — a snapshot its own history proves is promoted automatically
        // at the renewal (ContractedPriceEvidence::promote), so it is not shown as blocked waiting for a confirmation
        $reliable = $sub->hasReliableContractedPrice() || ContractedPriceEvidence::evaluate($sub)['proven'];
        // ADR-962.94 — the amounts of the next renewal as it will bill them (RenewalQuote : due plan change, migration,
        // add-ons per period, coupon, tax, wallet) — before : plan + monthly add-ons excl. tax, no coupon, no ×12 in yearly
        $quote = \App\Core\Billing\RenewalQuote::for($sub, $company);
        /** @var ?\App\Core\Billing\DTOs\PriceBreakdown $bd */
        $bd = $quote['breakdown'] ?? null;
        $addons = $bd ? (int) array_sum(array_map(fn ($l) => $l->amount, $bd->addonLines())) : 0;

        $kind = match (true) {
            (bool) $sub->cancel_at_period_end => 'ends',
            $sub->status === 'trialing' => 'trial_conversion',
            $sub->status === 'pending' => 'awaiting_approval',
            default => 'renewal',
        };

        $outstanding = Invoice::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereIn('status', ['open', 'overdue', 'uncollectible'])->orderBy('due_at')->get(['id', 'number', 'status', 'amount_due', 'due_at', 'next_retry_at', 'retry_count']);
        $processing = \App\Core\Billing\PaymentInFlight::processingIds($company->id); // ADR-962.59
        $overdue = $outstanding->firstWhere('status', 'overdue');
        $open = $outstanding->firstWhere('status', 'open');
        $scheduled = ScheduledDebit::where('company_id', $company->id)->pending()->orderBy('debit_date')->first();
        $profile = CompanyPaymentProfile::where('company_id', $company->id)->where('is_default', true)->first();
        $walletBalance = WalletLedger::balance($company);
        $walletApplies = (bool) (PlatformBillingPolicy::instance()->auto_apply_wallet_credit ?? false) && $walletBalance > 0;

        $lastPayment = Payment::where('company_id', $company->id)->latest('id')->first();
        // SCA : the webhook records Stripe's failure_code ; the synchronous path keeps an open invoice (ADR-962.48)
        $lastSca = $lastPayment && $open && $lastPayment->invoice_id === $open->id && $lastPayment->status === 'failed'
            && (data_get($lastPayment->metadata, 'failure_code') === 'authentication_required'
                || str_contains(mb_strtolower((string) data_get($lastPayment->metadata, 'error')), 'authenticat'));

        [$state, $reason, $nextAction, $nextActionAt] = match (true) {
            $sub->status === 'suspended' || $company->status === 'suspended' => ['suspended', 'unpaid_after_recovery', 'customer_payment', null],
            // ADR-962.59 — a bank payment is being processed : nobody has to act, no second collection
            $outstanding->contains(fn ($i) => isset($processing[$i->id])) => ['payment_processing', 'bank_processing', 'none', null],
            // ADR-962.51 (F2e) — the default method is flagged : the schedule goes on but no bank attempt until replaced
            $overdue !== null && $profile && ! \App\Core\Billing\Dunning\PaymentMethodHealth::usableFor($profile, $overdue->id) => ['awaiting_customer', 'payment_method_unusable', 'customer_new_payment_method', $overdue->next_retry_at],
            $overdue !== null && $overdue->next_retry_at !== null => ['retry_planned', 'payment_refused', 'automatic_retry', $overdue->next_retry_at],
            $overdue !== null => ['blocked', 'overdue_without_retry', 'platform_review', null],
            $lastSca => ['awaiting_customer', 'authentication_required', 'customer_authentication', null],
            $scheduled !== null => ['debit_scheduled', 'sepa_debit_planned', 'automatic_debit', $scheduled->debit_date],
            $sub->status === 'pending' && $sub->plan_price_cents === null => ['blocked', 'missing_snapshot', 'confirm_price', null],
            $sub->status === 'pending' => ['awaiting_approval', 'awaiting_approval', 'platform_approval', null],
            ! $reliable && ! in_array($kind, ['ends'], true) => ['blocked', ContractedPriceEvidence::evaluate($sub)['reason'], 'confirm_price', null],
            (bool) ($meta['renewal_review_required'] ?? false) => ['blocked', 'renewal_review_required', 'platform_review', null],
            $open !== null => ['awaiting_payment', 'invoice_open', $profile ? 'automatic_charge' : 'customer_payment', $open->due_at],
            ! $profile && ! $walletApplies && (int) $sub->plan_price_cents > 0 && $kind !== 'ends' => ['no_payment_method', 'no_payment_method', 'add_payment_method', null],
            default => ['ok', null, 'none', null],
        };

        return [
            'has_subscription' => true,
            'currency' => $currency,
            'subscription_id' => $sub->id,
            'status' => $sub->status,
            'kind' => $kind,
            'due_date' => optional($kind === 'trial_conversion' ? ($sub->trial_ends_at ?? $sub->current_period_end) : $sub->current_period_end)->toIso8601String(),
            'interval' => $sub->interval,
            'contracted_cents' => $sub->plan_price_cents === null ? null : (int) $sub->plan_price_cents,
            'addons_cents' => $addons,
            // ADR-962.94 : excl. tax AFTER the coupon, as the renewal invoice (null when the renewal bills nothing)
            'amount_excl_tax_cents' => $bd?->subtotal,
            'projection' => [
                'bills' => (bool) $quote['bills'], 'kind' => $quote['kind'], 'deferred_reason' => $quote['deferred_reason'],
                'plan_key' => $quote['plan_key'] ?? null, 'interval' => $quote['interval'] ?? null,
                'period_start' => $quote['period_start'] ?? null, 'period_end' => $quote['period_end'] ?? null,
                'plan_cents' => $bd?->planLine()?->unitAmount, 'addons_cents' => $bd ? $addons : null,
                'discount_cents' => $bd?->discountLine() ? -$bd->discountLine()->amount : null, 'coupon' => $bd?->coupon?->toArray(),
                'subtotal_cents' => $bd?->subtotal, 'tax_rate_bps' => $bd?->taxRateBps, 'tax_cents' => $bd?->taxAmount, 'total_cents' => $bd?->total,
                'wallet_credit_cents' => $bd ? (int) $quote['estimated_wallet_credit'] : null,
                'amount_due_cents' => $bd ? (int) $quote['estimated_amount_due'] : null,
                'plan_change' => $quote['plan_change'], 'price_migration' => $quote['price_migration'],
            ],
            'price_proven' => $reliable,
            'price_source' => $sub->plan_price_source,
            'settlement' => [
                'wallet_first' => $walletApplies,
                'wallet_balance_cents' => $walletBalance,
                'method' => $profile ? ['method_key' => $profile->method_key, 'label' => $profile->label, 'provider_key' => $profile->provider_key,
                    'unusable_reason' => $profile->metadata['unusable_reason'] ?? null] : null,
                'scheduled_debit_date' => optional($scheduled?->debit_date)->toDateString(),
            ],
            'state' => $state,
            'reason' => $reason,
            'next_action' => $nextAction,
            'next_action_at' => $nextActionAt ? \Illuminate\Support\Carbon::parse($nextActionAt)->toIso8601String() : null,
            'outstanding' => $outstanding->map(fn ($i) => ['id' => $i->id, 'number' => $i->number, 'status' => $i->status, 'amount_due_cents' => (int) $i->amount_due, 'retry_count' => (int) $i->retry_count, 'payment_in_flight' => isset($processing[$i->id])])->values()->all(),
            'last_attempt' => $lastPayment ? [
                'at' => optional($lastPayment->created_at)->toIso8601String(),
                'status' => $lastPayment->status,
                'amount_cents' => (int) $lastPayment->amount,
                'reference' => str_starts_with((string) $lastPayment->provider_payment_id, 'failed-') ? null : $lastPayment->provider_payment_id,
                'invoice_id' => $lastPayment->invoice_id,
                'invoice_number' => $lastPayment->invoice_id ? Invoice::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($lastPayment->invoice_id)->value('number') : null,
            ] : null,
        ];
    }
}
