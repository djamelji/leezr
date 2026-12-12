<?php

namespace App\Core\Billing\ReadModels;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\CompanyWalletTransaction;
use App\Core\Billing\Invoice;
use App\Core\Billing\LedgerEntry;
use App\Core\Billing\Payment;
use App\Core\Billing\PaymentPolicy;
use App\Core\Billing\PlanChangeIntent;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\PricingEngine;
use App\Core\Billing\Subscription;
use App\Core\Billing\TaxResolver;
use App\Core\Billing\WalletLedger;
use App\Core\Models\Company;
use App\Core\Modules\PlatformModule;
use App\Core\Plans\Plan;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Read-only queries for company billing.
 * All methods are company-scoped — no cross-company data leakage.
 */
class CompanyBillingReadService
{
    /** ADR-962.52 — the Stripe payment module is installed, active and has its keys (presence only, never read out). */
    private static function paymentModuleReady(): bool
    {
        try {
            $m = \App\Core\Billing\PlatformPaymentModule::where('provider_key', 'stripe')->first();

            return (bool) ($m?->is_installed && $m?->is_active
                && ($m->getStripePublishableKey() ?? config('billing.stripe.key'))
                && ($m->getStripeSecretKey() ?? config('billing.stripe.secret')));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Billing overview: subscription + plan + addons + wallet + trial + payment method.
     */
    public static function overview(Company $company): array
    {
        $subscription = static::currentSubscription($company);
        $commercialState = $company->governingSubscription()?->commercialState(); // ADR-962.90 (ended states too)
        $walletBalance = WalletLedger::balance($company);
        $currency = WalletLedger::ensureWallet($company)->currency;

        // ADR-968.3 — « reste à encaisser » = the canonical outstanding (open, overdue, or uncollectible not written off, with a
        // remaining amount) — an invoice in recovery after a failed SEPA debit is still owed and is no longer forgotten
        $receivables = app(ReceivablesReadService::class)->snapshot($company->id)['currencies'];
        $outstandingCount = array_sum(array_column($receivables, 'outstanding_count'));
        // one currency per company in practice ; never a sum across currencies (the wallet's currency slice otherwise)
        $outstandingAmount = (int) (count($receivables) === 1 ? reset($receivables)['outstanding_cents'] : ($receivables[strtoupper($currency)]['outstanding_cents'] ?? 0));

        // ADR-614 (LOT 2 — vérité financière): truthful classification for the owner UI.
        // Count PARENT invoices only (annexes, ADR-328, are not standalone bills), and separate
        // "not yet due" from "overdue" so a document that is merely awaiting its due date is NEVER
        // presented as a payment problem. A real payment problem = an overdue document OR a payment
        // that actually failed on a still-open/overdue invoice.
        $parentOutstanding = Invoice::where('company_id', $company->id)
            ->whereNull('parent_invoice_id')
            ->whereIn('status', ['open', 'overdue']);

        $invoicesNotDue = (clone $parentOutstanding)
            ->where('status', 'open')->where('due_at', '>=', now())->count();

        // ADR-962.59 — an invoice whose bank payment is being processed is « en cours », never « à régulariser » :
        // the customer is not told to pay what their bank is already paying.
        $processing = \App\Core\Billing\PaymentInFlight::processingIds($company->id);
        $inFlight = Invoice::where('company_id', $company->id)->whereIn('status', ['open', 'overdue'])
            ->whereIn('id', array_keys($processing))->get(['id', 'amount_due', 'parent_invoice_id']);

        $invoicesOverdue = (clone $parentOutstanding)
            ->where(fn ($q) => $q->where('status', 'overdue')
                ->orWhere(fn ($q2) => $q2->where('status', 'open')->where('due_at', '<', now())))
            ->whereNotIn('id', array_keys($processing))
            ->count();

        $openInvoiceIds = Invoice::where('company_id', $company->id)
            ->whereIn('status', ['open', 'overdue'])->whereNotIn('id', array_keys($processing))->pluck('id');
        $hasFailedPayment = $openInvoiceIds->isNotEmpty() && Payment::where('company_id', $company->id)
            ->where('status', 'failed')->whereIn('invoice_id', $openInvoiceIds)->exists();

        // Plan details
        $plan = null;
        if ($subscription) {
            $planModel = Plan::where('key', $subscription['plan_key'])->first();
            if ($planModel) {
                $plan = [
                    'key' => $planModel->key,
                    'name' => $planModel->name,
                    'price_monthly' => $planModel->price_monthly,
                    'price_yearly' => $planModel->price_yearly,
                ];
            }
        }

        // Active addons (with module names)
        $moduleKeys = CompanyAddonSubscription::where('company_id', $company->id)
            ->active()
            ->pluck('module_key')
            ->toArray();

        $moduleNames = ! empty($moduleKeys)
            ? PlatformModule::whereIn('key', $moduleKeys)->pluck('name', 'key')->toArray()
            : [];

        $addons = CompanyAddonSubscription::where('company_id', $company->id)
            ->active()
            ->get()
            ->map(fn ($a) => [
                'module_key' => $a->module_key,
                'name' => $moduleNames[$a->module_key] ?? $a->module_key,
                'amount_cents' => $a->amount_cents,
                'interval' => $a->interval,
            ])
            ->toArray();

        // Trial info
        $trial = null;
        // ADR-962.90 : a trial banner only while the trial RUNS — an ended trial is « trial_ended_payment_due », never « 0 days left »
        if ($subscription && $subscription['status'] === 'trialing' && $subscription['trial_ends_at']
            && in_array($subscription['commercial_state'] ?? null, ['trial', 'trial_ending'], true)) {
            $trialEnd = \Carbon\Carbon::parse($subscription['trial_ends_at']);
            $daysRemaining = max(0, (int) now()->diffInDays($trialEnd, false));
            $planModel ??= Plan::where('key', $subscription['plan_key'])->first();
            $trial = [
                'ends_at' => $subscription['trial_ends_at'],
                'days_remaining' => $daysRemaining,
                'total_days' => $planModel?->trial_days ?? 14,
            ];
        }

        // Default payment method
        $defaultCard = CompanyPaymentProfile::where('company_id', $company->id)
            ->where('is_default', true)
            ->first();

        $paymentMethod = $defaultCard ? [
            'brand' => $defaultCard->metadata['brand'] ?? 'unknown',
            'last4' => $defaultCard->metadata['last4'] ?? '****',
            'exp_month' => $defaultCard->metadata['exp_month'] ?? null,
            'exp_year' => $defaultCard->metadata['exp_year'] ?? null,
        ] : null;

        // Billing email: dynamic field → owner email fallback
        $billingEmail = \App\Core\Fields\FieldValue::where('model_type', 'company')
            ->where('model_id', $company->id)
            ->whereHas('definition', fn ($q) => $q->where('code', 'billing_email'))
            ->value('value');

        if (! $billingEmail) {
            $billingEmail = $company->memberships()
                ->where('role', 'owner')
                ->with('user:id,email')
                ->first()
                ?->user?->email;
        }

        return [
            'subscription' => $subscription,
            'commercial_state' => $commercialState, // ADR-962.90
            'plan' => $plan,
            'addons' => $addons,
            'trial' => $trial,
            'wallet_balance' => $walletBalance,
            'outstanding_invoices' => $outstandingCount,
            'outstanding_amount' => $outstandingAmount,
            // ADR-614: truthful, reconciled counts for honest alerting (parent invoices only).
            'invoices_not_due' => $invoicesNotDue,
            'invoices_overdue' => $invoicesOverdue,
            'has_failed_payment' => $hasFailedPayment,
            'has_payment_issue' => $invoicesOverdue > 0 || $hasFailedPayment
                || (($subscription['status'] ?? null) === 'past_due' && $inFlight->isEmpty()),
            // ADR-962.59 — bank payments being processed : shown as such, no action asked from the customer
            'invoices_in_flight' => $inFlight->whereNull('parent_invoice_id')->count(),
            'in_flight_amount' => (int) $inFlight->sum('amount_due'),
            // ADR-623 (LOT 6f): real self-service payability. Only the Stripe provider supports
            // collectInvoice; `internal` throws (manual approval) and `null` is a no-op. A "Pay"
            // action must NOT be offered when the provider cannot actually collect online.
            // ADR-962.54 — the self-service payment page (InvoiceBatchPayService : on-session PaymentIntent, card + SCA
            // in the browser, wallet first) only needs the Stripe module ; an `internal` subscription (Leezr drives the
            // renewals, Stripe only collects) no longer hides it. No subscription → still no online payment.
            // ADR-962.59 — a SUSPENDED subscription (unpaid after recovery) must be payable online : paying is precisely
            // what lifts the suspension (DunningEngine::checkReactivation). currentSubscription() leaves it out, so the
            // customer was told « contact support » for the one action that unblocks them.
            'can_pay_online' => ($subscription['provider'] ?? null) === 'stripe'
                || (($subscription !== null || Subscription::where('company_id', $company->id)->where('status', 'suspended')->exists())
                    && self::paymentModuleReady()),
            // ADR-962.52 — registering a card / IBAN depends on the payment MODULE, not on the subscription's provider :
            // Leezr drives renewals itself and charges the saved method through Stripe even for an `internal`
            // subscription (InvoiceAutoChargeService). Gating it on can_pay_online left those customers unable to
            // record any payment method, so nothing could ever be debited.
            'can_register_payment_method' => self::paymentModuleReady(),
            // ADR-585: consolidated finance summary sharing the Platform ledger definitions
            // (billed / paid / outstanding = ledger AR / overdue), per currency, in cents.
            'finance_summary' => self::financeSummary($company),
            'currency' => $currency,
            'payment_method' => $paymentMethod,
            'allowed_payment_methods' => PaymentPolicy::allowedMethods($company),
            'billing_email' => $billingEmail,
        ];
    }

    /**
     * Paginated invoice list with optional filters.
     *
     * Filters: status, from (date), to (date)
     */
    public static function invoices(Company $company, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Invoice::where('company_id', $company->id)
            ->whereNotNull('finalized_at')
            ->orderByDesc('issued_at');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['from'])) {
            $query->where('issued_at', '>=', $filters['from']);
        }

        if (! empty($filters['to'])) {
            $query->where('issued_at', '<=', $filters['to']);
        }

        $page = $query->paginate(min($perPage, 50));
        $processing = \App\Core\Billing\PaymentInFlight::processingIds($company->id);
        $page->getCollection()->each(fn ($inv) => $inv->setAttribute('payment_in_flight', isset($processing[$inv->id])));

        return $page;
    }

    /**
     * Single invoice detail with lines and credit notes.
     * Returns null if not found or not owned by company.
     */
    public static function invoiceDetail(Company $company, int $invoiceId): ?array
    {
        $invoice = Invoice::with(['lines', 'creditNotes', 'parentInvoice', 'annexes'])
            ->where('company_id', $company->id)
            ->where('id', $invoiceId)
            ->first();

        if (! $invoice) {
            return null;
        }

        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'billing_model_version' => (int) ($invoice->billing_model_version ?? 1), // ADR-632 (M8)
            'display_number' => $invoice->displayNumber(),
            'is_annexe' => $invoice->isAnnexe(),
            'parent_invoice_id' => $invoice->parent_invoice_id,
            'parent_number' => $invoice->parentInvoice?->number,
            'annexe_suffix' => $invoice->annexe_suffix,
            'annexes' => $invoice->annexes->map(fn ($a) => [
                'id' => $a->id,
                'display_number' => $a->displayNumber(),
                'amount' => $a->amount,
                'status' => $a->status,
                'issued_at' => $a->issued_at?->toISOString(),
            ])->toArray(),
            'status' => $invoice->status,
            'amount' => $invoice->amount,
            'subtotal' => $invoice->subtotal,
            'tax_amount' => $invoice->tax_amount,
            'tax_rate_bps' => $invoice->tax_rate_bps,
            'wallet_credit_applied' => $invoice->wallet_credit_applied,
            'wallet_credit_sources' => static::walletCreditSources($invoice),
            'amount_due' => $invoice->amount_due,
            'payment_in_flight' => isset(\App\Core\Billing\PaymentInFlight::processingIds($company->id)[$invoice->id]), // ADR-962.59
            'currency' => $invoice->currency,
            'period_start' => $invoice->period_start?->toDateString(),
            'period_end' => $invoice->period_end?->toDateString(),
            'issued_at' => $invoice->issued_at?->toISOString(),
            'due_at' => $invoice->due_at?->toISOString(),
            'paid_at' => $invoice->paid_at?->toISOString(),
            'finalized_at' => $invoice->finalized_at?->toISOString(),
            'voided_at' => $invoice->voided_at?->toISOString(),
            'retry_count' => $invoice->retry_count,
            'next_retry_at' => $invoice->next_retry_at?->toISOString(),
            'notes' => $invoice->notes, // printed on the invoice document
            'provider' => $invoice->provider,
            'billing_snapshot' => $invoice->billing_snapshot,
            'lines' => $invoice->lines->map(fn ($line) => [
                'id' => $line->id,
                'type' => $line->type,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_amount' => $line->unit_amount,
                'amount' => $line->amount,
                'module_key' => $line->module_key,
                'service_period_start' => $line->period_start?->toDateString(),
                'service_period_end' => $line->period_end?->toDateString(),
            ])->toArray(),
            // ADR-632 (M8): V2 consolidated sections from the persisted analytical ventilation (M7).
            // No recompute in Vue; amounts reconcile to the invoice totals. Empty for V1.
            'consolidated_sections' => static::consolidatedSections($invoice),
            'credit_notes' => $invoice->creditNotes->map(fn ($cn) => [
                'id' => $cn->id,
                'number' => $cn->number,
                'amount' => $cn->amount,
                'status' => $cn->status,
                'reason' => $cn->reason,
                'issued_at' => $cn->issued_at?->toISOString(),
                'applied_at' => $cn->applied_at?->toISOString(),
            ])->toArray(),
            'payments' => Payment::where('invoice_id', $invoice->id)
                ->where('company_id', $company->id)
                ->orderByDesc('created_at')
                ->get()
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'amount' => $p->amount,
                    'currency' => $p->currency,
                    'status' => $p->status,
                    'provider' => $p->provider,
                    'created_at' => $p->created_at->toISOString(),
                ])->toArray(),
            // ADR-962.95 : ledger entries (account codes, correlation ids) and provider ids are Platform-only
        ];
    }

    /**
     * Pending or rejected subscription awaiting admin decision (ADR-289).
     */
    public static function pendingSubscription(Company $company): ?array
    {
        $subscription = Subscription::where('company_id', $company->id)
            ->whereIn('status', ['pending', 'rejected'])
            ->latest()
            ->first();

        if (! $subscription) {
            return null;
        }

        return [
            'id' => $subscription->id,
            'plan_key' => $subscription->plan_key,
            'interval' => $subscription->interval,
            'status' => $subscription->status,
            'created_at' => $subscription->created_at->toISOString(),
            'updated_at' => $subscription->updated_at->toISOString(),
        ];
    }

    /**
     * Current active/trialing/past_due subscription for the company.
     */
    /**
     * Consolidated, per-currency finance summary for a company (ADR-585). Shares the Platform
     * ledger definitions so the two cockpits never contradict each other:
     *   billed  = Σ invoice amount (finalized, non-void)
     *   paid    = ledger CASH net (encaissé)
     *   outstanding = ledger AR net (= net recoverable, same as Platform receivables)
     *   overdue = Σ amount_due of past-due open invoices (document view)
     * A `reconciled` flag + `gap_cents` expose any ledger↔documents divergence (never hidden).
     *
     * @return array<int, array<string, mixed>> one entry per currency, integer cents
     */
    public static function financeSummary(Company $company): array
    {
        $recv = collect(FinanceReconciliationService::receivablesBreakdown($company->id))->keyBy('currency');

        $cash = LedgerEntry::where('company_id', $company->id)->where('account_code', 'CASH')
            ->selectRaw('currency, SUM(debit) d, SUM(credit) c')->groupBy('currency')->get()->keyBy('currency');

        $billed = Invoice::where('company_id', $company->id)->where('status', '!=', 'void')
            ->selectRaw('currency, SUM(amount) billed, SUM(amount - amount_due) settled, MIN(COALESCE(issued_at, created_at)) since')
            ->groupBy('currency')->get()->keyBy('currency');

        $overdue = Invoice::where('company_id', $company->id)->whereIn('status', ['open', 'overdue'])
            ->where('amount_due', '>', 0)->whereNotNull('due_at')->where('due_at', '<', now())
            ->selectRaw('currency, SUM(amount_due) overdue')->groupBy('currency')->get()->keyBy('currency');

        $currencies = collect([$recv->keys(), $cash->keys(), $billed->keys()])->flatten()->unique()->values();

        return $currencies->map(fn ($cur) => [
            'currency' => $cur,
            'billed_cents' => (int) ($billed[$cur]->billed ?? 0),
            'paid_cents' => (int) round((float) ($cash[$cur]->d ?? 0) - (float) ($cash[$cur]->c ?? 0)),
            // ADR-964.3 — same scope as « billed » (invoices not voided) : settled by card, balance or credit note.
            // paid_cents stays the cash actually received (ledger), which also counts voided invoices and top-ups.
            'settled_cents' => (int) ($billed[$cur]->settled ?? 0),
            'since' => isset($billed[$cur]->since) ? \Illuminate\Support\Carbon::parse($billed[$cur]->since)->toDateString() : null,
            'outstanding_cents' => (int) ($recv[$cur]['net_recoverable_cents'] ?? 0),
            'overdue_cents' => (int) ($overdue[$cur]->overdue ?? 0),
            'reconciled' => (bool) ($recv[$cur]['reconciled'] ?? true),
            'gap_cents' => (int) ($recv[$cur]['gap_cents'] ?? 0),
        ])->all();
    }

    public static function currentSubscription(Company $company): ?array
    {
        // ADR-962.90 : the CURRENT subscription first — latest() alone could return a replaced one created the same second
        $subscription = Subscription::where('company_id', $company->id)
            ->whereIn('status', ['active', 'trialing', 'past_due'])
            ->orderByRaw('CASE WHEN is_current = 1 THEN 0 ELSE 1 END')
            ->latest()
            ->orderByDesc('id')
            ->first();

        if (! $subscription) {
            return null;
        }

        $scheduledIntent = PlanChangeIntent::where('company_id', $company->id)
            ->scheduled()
            ->first();

        return [
            'id' => $subscription->id,
            'plan_key' => $subscription->plan_key,
            'interval' => $subscription->interval,
            'status' => $subscription->status,
            'commercial_state' => $subscription->commercialState(), // ADR-962.90
            'provider' => $subscription->provider,
            'current_period_start' => $subscription->current_period_start?->toISOString(),
            'current_period_end' => $subscription->current_period_end?->toISOString(),
            'trial_ends_at' => $subscription->trial_ends_at?->toISOString(),
            'cancel_at_period_end' => $subscription->cancel_at_period_end ?? false,
            'created_at' => $subscription->created_at->toISOString(),
            // ADR-587: the CONTRACTED price (cents) honoured at renewal — may differ from the current
            // public catalog price. The cockpit shows this, not the public price.
            'plan_price_cents' => $subscription->contractedPlanPriceCents(),
            // ADR-575 / ADR-585: deferred renewal awaiting manual review — surfaced so the company
            // sees the next invoice is NOT confirmed and that NO retroactive charge is auto-triggered.
            'renewal_review_required' => (bool) ($subscription->metadata['renewal_review_required'] ?? false),
            'renewal_deferred_at' => $subscription->metadata['renewal_deferred_at'] ?? null,
            'scheduled_change' => $scheduledIntent ? [
                'id' => $scheduledIntent->id,
                'from_plan_key' => $scheduledIntent->from_plan_key,
                'to_plan_key' => $scheduledIntent->to_plan_key,
                // ADR-964.5 — the company reads the offer's name (« Pro »), never its key (« pro »)
                'to_plan_name' => \App\Core\Plans\Plan::where('key', $scheduledIntent->to_plan_key)->value('name') ?? $scheduledIntent->to_plan_key,
                'interval_from' => $scheduledIntent->interval_from,
                'interval_to' => $scheduledIntent->interval_to,
                'timing' => $scheduledIntent->timing,
                'effective_at' => $scheduledIntent->effective_at?->toISOString(),
            ] : null,
            // ADR-964.1 (D) — a scheduled upgrade held at renewal, awaiting the payment of its supplement (pay or cancel)
            'awaiting_change' => ($held = \App\Core\Billing\ScheduledUpgradeGate::awaiting($company)) ? [
                'id' => $held->id,
                'to_plan_key' => $held->to_plan_key,
                'interval_to' => $held->interval_to,
                'expires_at' => $held->proration_snapshot['awaiting_payment']['expires_at'] ?? null,
            ] : null,
        ];
    }

    /**
     * Next invoice preview: plan + addons + tax + wallet + estimated amount_due.
     *
     * Uses the same tax/wallet logic as InvoiceIssuer::finalize() to produce
     * an honest estimate. Flagged with is_estimate=true.
     */
    /**
     * ADR-962.94 — the next invoice as the next renewal will bill it : RenewalQuote (the rules BillingRenewCommand applies —
     * due plan change, tariff migration and its notice hold, anchor proration, add-ons per period, coupon, tax, wallet first)
     * on the GOVERNING subscription (ADR-571), the one Platform reads too. Null when nothing will be billed (free offer,
     * ending at period end, no running subscription). A renewal held for review keeps its amount with bills = false.
     */
    public static function nextInvoicePreview(Company $company): ?array
    {
        $subscription = $company->governingSubscription();
        if (! $subscription) {
            return null;
        }
        $quote = \App\Core\Billing\RenewalQuote::for($subscription, $company);
        if (! isset($quote['breakdown'])) {
            return null; // nothing will be billed : free offer, ending, no running subscription
        }

        /** @var \App\Core\Billing\DTOs\PriceBreakdown $breakdown */
        $breakdown = $quote['breakdown'];
        $wallet = (int) $quote['estimated_wallet_credit'];
        $planLine = $breakdown->planLine();
        $trialRemainingDays = $subscription->status === 'trialing' && $subscription->trial_ends_at
            ? max(0, (int) now()->diffInDays($subscription->trial_ends_at, false)) : null;

        return [
            'is_estimate' => true,
            'currency' => $breakdown->currency,
            'plan' => $planLine ? [
                'name' => \App\Core\Plans\Plan::where('key', $quote['plan_key'])->value('name') ?? $quote['plan_key'],
                'price' => $planLine->unitAmount,
                'interval' => $quote['interval'],
            ] : null,
            'addons' => array_map(fn ($l) => ['module_key' => $l->moduleKey, 'name' => $l->description, 'price' => $l->unitAmount], $breakdown->addonLines()),
            'coupon' => $breakdown->coupon?->toArray(),
            'subtotal' => $breakdown->subtotal,
            'tax_rate_bps' => $breakdown->taxRateBps,
            'tax_exemption_reason' => $breakdown->taxExemptionReason,
            'tax_amount' => $breakdown->taxAmount,
            'total' => $breakdown->total,
            'wallet_balance' => (int) $quote['wallet_balance'],
            'estimated_wallet_credit' => $wallet,
            'estimated_wallet_credit_sources' => $wallet > 0 ? static::companySafeSources(WalletLedger::computeFifoBreakdown($company, $wallet)) : [],
            'estimated_amount_due' => (int) $quote['estimated_amount_due'],
            'next_billing_date' => optional($subscription->current_period_end)->toDateString(),
            // Period boundary has passed → renewal is due now, not a future estimate (audit 13).
            'renewal_overdue' => (bool) $quote['renewal_overdue'],
            'subscription_status' => $subscription->status,
            'trial_remaining_days' => $trialRemainingDays,
            // ADR-962.94 : what this estimate already accounts for
            'period_start' => $quote['period_start'],
            'period_end' => $quote['period_end'],
            'plan_change' => $quote['plan_change'],
            'price_migration' => $quote['price_migration'],
            // false : the renewal will not bill as is (tariff review, prolonged delay, renewal review) — the reason says why
            'bills' => (bool) $quote['bills'],
            'deferred_reason' => $quote['deferred_reason'],
        ];
    }

    /**
     * Plan change preview: proration + addon recalc + tax + wallet.
     *
     * Shows the financial impact of switching from the current plan to a new plan
     * BEFORE the user confirms. Same calculation pipeline as PlanChangeExecutor.
     */
    /** ADR-324: planChangePreview via PricingEngine. */
    /** ADR-962.91 (D2) — what the company already uses beyond the target plan's limits (members, storage). */
    public static function overLimitsFor(Company $company, string $toPlanKey): array
    {
        $limits = \App\Core\Plans\PlanRegistry::definitions()[$toPlanKey]['limits'] ?? [];
        $out = [];

        $members = isset($limits['members']) ? (int) $limits['members'] : null;
        $used = \App\Company\Security\MemberQuota::used($company);
        if ($members !== null && $used > $members) {
            $out[] = ['key' => 'members', 'used' => $used, 'limit' => $members];
        }

        $gb = isset($limits['storage_quota_gb']) ? (int) $limits['storage_quota_gb'] : null;
        if ($gb !== null && $gb > 0) {
            $usedBytes = (int) \App\Core\Storage\StorageQuotaService::usage($company)['used_bytes'];
            if ($usedBytes > $gb * 1024 ** 3) {
                $out[] = ['key' => 'storage', 'used' => round($usedBytes / 1024 ** 3, 2), 'limit' => $gb];
            }
        }

        return $out;
    }

    public static function planChangePreview(Company $company, string $toPlanKey, string $toInterval = 'monthly'): ?array
    {
        $subscription = Subscription::where('company_id', $company->id)
            ->whereIn('status', ['active', 'trialing'])
            ->with('coupon')
            ->latest()
            ->first();

        if (! $subscription) {
            return null;
        }

        $pcb = PricingEngine::forPlanChange($company, $subscription, $toPlanKey, $toInterval, $company->market?->locale ?? 'fr-FR');

        // Runtime: wallet
        $policy = PlatformBillingPolicy::instance();
        $walletBalance = WalletLedger::balance($company);

        // Immediate financial impact
        $immediateDue = $pcb->prorationDetails ? $pcb->prorationDetails['net'] : 0;
        $immediateTax = $pcb->immediate?->taxAmount ?? 0;
        $immediateTotal = $pcb->immediate?->total ?? 0;

        // ADR-337: Wallet credit must be TTC (same as PlanChangeExecutor)
        $estimatedWalletCreditAdded = 0;
        if ($immediateDue < 0) {
            $creditHt = abs($immediateDue);
            $creditTax = TaxResolver::compute($creditHt, $pcb->immediate?->taxRateBps ?? 0);
            $estimatedWalletCreditAdded = ($policy->tax_mode ?? 'none') === 'inclusive'
                ? $creditHt
                : $creditHt + $creditTax;
        }
        $estimatedWalletDeduction = 0;
        if ($policy->auto_apply_wallet_credit && $immediateTotal > 0 && $walletBalance > 0) {
            $estimatedWalletDeduction = min($walletBalance, $immediateTotal);
        }
        $estimatedAmountDue = max(0, $immediateTotal - $estimatedWalletDeduction);

        // Fiscal context
        $taxMode = $policy->tax_mode ?? 'none';
        $market = $company->market_key
            ? \App\Core\Markets\Market::where('key', $company->market_key)->first()
            : null;
        $legalStatus = ($company->legal_status_key && $company->market_key)
            ? \App\Core\Markets\LegalStatus::where('key', $company->legal_status_key)
                ->where('market_key', $company->market_key)
                ->first()
            : null;

        // Addon totals
        $addonsTotalCurrent = array_sum(array_column($pcb->addonLines, 'current_amount'));
        $addonsTotalNew = array_sum(array_column($pcb->addonLines, 'new_amount'));

        // Next period coupon discount
        $nextCouponDiscount = $pcb->nextPeriod->discountLine()?->amount ?? 0;

        return [
            'is_estimate' => true,
            'timing' => $pcb->timing,
            'is_upgrade' => $pcb->isUpgrade,
            'is_interval_change' => $pcb->isIntervalChange,
            'currency' => $pcb->currency,
            // ADR-962.91 (D2) : usage already above the target plan's limits — nothing is deleted, nothing blocks the
            // change ; only NEW creations are refused until the company is back under the limit. Said BEFORE confirming.
            'over_limits' => static::overLimitsFor($company, $toPlanKey),

            'tax_mode' => $taxMode,
            'tax_rate_bps' => $pcb->nextPeriod->taxRateBps,
            'tax_exemption_reason' => $pcb->nextPeriod->taxExemptionReason,
            'market_name' => $market?->name,
            'legal_status_name' => $legalStatus?->name,

            'from_plan' => $pcb->fromPlan,
            'to_plan' => $pcb->toPlan,

            'active_coupon' => $pcb->activeCoupon?->toArray(),

            'proration' => $pcb->prorationDetails,

            'addons' => $pcb->addonLines,
            'addons_total_current' => $addonsTotalCurrent,
            'addons_total_new' => $addonsTotalNew,

            'wallet_balance' => $walletBalance,

            'immediate' => [
                'subtotal' => $pcb->immediate?->subtotal ?? 0,
                'tax_rate_bps' => $pcb->immediate?->taxRateBps ?? 0,
                'tax_amount' => $immediateTax,
                'total' => $immediateTotal,
                'wallet_deduction' => $estimatedWalletDeduction,
                'wallet_credit_added' => $estimatedWalletCreditAdded,
                'estimated_amount_due' => $estimatedAmountDue,
            ],

            'next_period' => [
                'plan_price' => $pcb->toPlan['price'],
                'coupon_discount' => $nextCouponDiscount,
                'addons_total' => $addonsTotalNew,
                'subtotal' => $pcb->nextPeriod->subtotal,
                'tax_rate_bps' => $pcb->nextPeriod->taxRateBps,
                'tax_amount' => $pcb->nextPeriod->taxAmount,
                'total' => $pcb->nextPeriod->total,
                'interval' => $pcb->toPlan['interval'] ?? $toInterval,
            ],
        ];
    }

    /**
     * ADR-335: Retrieve FIFO wallet credit sources for an invoice.
     *
     * If the debit transaction has stored sources (metadata), use those.
     * Otherwise (pre-ADR-335 invoices), reconstruct the FIFO breakdown
     * by replaying credits/debits up to the transaction date.
     */
    /**
     * ADR-962.95 — FIFO wallet sources as a COMPANY may read them : a Platform adjustment carries the operator's free
     * reason (internal) → replaced by a generic label ; system descriptions (proration, credit note…) are kept.
     */
    public static function companySafeSources(array $sources): array
    {
        // never an internal text : an operator's reason, or the technical label of a spend reservation (ADR-964.2)
        return array_map(fn ($src) => match ($src['source_type'] ?? null) {
            'admin_adjustment' => ['description' => __('billing.wallet_adjustment')] + $src,
            'spend_intent' => ['description' => __('billing.wallet_spend_released')] + $src,
            default => $src,
        }, $sources);
    }

    public static function walletCreditSources(Invoice $invoice): array
    {
        return static::companySafeSources(static::rawWalletCreditSources($invoice));
    }

    private static function rawWalletCreditSources(Invoice $invoice): array
    {
        if (! $invoice->wallet_credit_applied || $invoice->wallet_credit_applied <= 0) {
            return [];
        }

        $walletDebit = CompanyWalletTransaction::where('source_type', 'invoice_payment')
            ->where('source_id', $invoice->id)
            ->first();

        if (! $walletDebit) {
            return [];
        }

        // Fast path: stored breakdown
        if (! empty($walletDebit->metadata['sources'])) {
            return $walletDebit->metadata['sources'];
        }

        // Fallback: reconstruct FIFO for pre-ADR-335 invoices
        return static::reconstructFifoBreakdown($walletDebit);
    }

    /**
     * Reconstruct FIFO breakdown for a historical wallet debit.
     *
     * Replays all credits and prior debits up to (but excluding) this debit,
     * then allocates this debit's amount across remaining credit balances.
     */
    private static function reconstructFifoBreakdown(CompanyWalletTransaction $debit): array
    {
        $credits = CompanyWalletTransaction::where('wallet_id', $debit->wallet_id)
            ->where('type', 'credit')
            ->where('created_at', '<=', $debit->created_at)
            ->orderBy('created_at')
            ->get();

        $priorDebits = CompanyWalletTransaction::where('wallet_id', $debit->wallet_id)
            ->where('type', 'debit')
            ->where('id', '!=', $debit->id)
            ->where('created_at', '<=', $debit->created_at)
            ->orderBy('created_at')
            ->get();

        // Track remaining balance per credit
        $remaining = [];

        foreach ($credits as $credit) {
            $remaining[$credit->id] = [
                'balance' => $credit->amount,
                'source_type' => $credit->source_type,
                'source_id' => $credit->source_id,
                'description' => $credit->description,
                'created_at' => $credit->created_at?->toIso8601String(),
            ];
        }

        // Consume with prior debits (FIFO)
        foreach ($priorDebits as $prior) {
            $toConsume = $prior->amount;

            foreach ($remaining as $creditId => &$entry) {
                if ($toConsume <= 0) {
                    break;
                }

                $consumed = min($toConsume, $entry['balance']);
                $entry['balance'] -= $consumed;
                $toConsume -= $consumed;

                if ($entry['balance'] <= 0) {
                    unset($remaining[$creditId]);
                }
            }

            unset($entry);
        }

        // Allocate this debit across remaining credit balances
        $sources = [];
        $toAllocate = $debit->amount;

        foreach ($remaining as $entry) {
            if ($toAllocate <= 0) {
                break;
            }

            $allocated = min($toAllocate, $entry['balance']);

            $sources[] = [
                'amount' => $allocated,
                'source_type' => $entry['source_type'],
                'source_id' => $entry['source_id'],
                'description' => $entry['description'],
                'created_at' => $entry['created_at'],
            ];

            $toAllocate -= $allocated;
        }

        return $sources;
    }

    /**
     * ADR-632 (M8) — sections consolidées V2 depuis la ventilation analytique persistée (M7).
     * Regroupe par famille (abonnement / modules / proratas / remises), avec périodes de service et
     * HT/TVA/TTC par ligne + sous-totaux + synthèse fiscale. AUCUN recalcul. Vide pour V1.
     */
    /**
     * ADR-632 (M8/M9): groups the persisted analytic ventilation of a V2 invoice into display sections
     * (subscription / modules / discounts / adjustments) + a fiscal summary. Public so the Platform read
     * service renders the exact same sections and amounts as Company (single source of truth, no recompute).
     * Returns [] for V1 invoices or when no analytics exist.
     */
    public static function consolidatedSections(Invoice $invoice): array
    {
        if ((int) ($invoice->billing_model_version ?? 1) !== 2) {
            return [];
        }

        $analytics = \App\Core\Billing\BillingInvoiceLineAnalytic::where('invoice_id', $invoice->id)->get();
        if ($analytics->isEmpty()) {
            return [];
        }

        $family = fn (string $type) => match ($type) {
            'plan' => 'subscription',
            'addon', 'module' => 'modules',
            'discount' => 'discounts',
            default => 'adjustments',
        };

        $sections = [];
        foreach ($analytics as $a) {
            $f = $family($a->prestation_type);
            $sections[$f]['key'] = $f;
            $sections[$f]['lines'][] = [
                'prestation_type' => $a->prestation_type,
                'module_key' => $a->module_key,
                'service_period_start' => $a->service_period_start?->toDateString(),
                'service_period_end' => $a->service_period_end?->toDateString(),
                'ht_cents' => $a->ht_cents,
                'tax_cents' => $a->tax_cents,
                'ttc_cents' => $a->ttc_cents,
                'invoice_line_id' => $a->invoice_line_id,
                'billable_event_id' => $a->billable_event_id,
            ];
            $sections[$f]['subtotal_ht_cents'] = ($sections[$f]['subtotal_ht_cents'] ?? 0) + $a->ht_cents;
            $sections[$f]['subtotal_tax_cents'] = ($sections[$f]['subtotal_tax_cents'] ?? 0) + $a->tax_cents;
            $sections[$f]['subtotal_ttc_cents'] = ($sections[$f]['subtotal_ttc_cents'] ?? 0) + $a->ttc_cents;
        }

        return [
            'sections' => array_values($sections),
            'fiscal_summary' => [
                'subtotal_ht_cents' => (int) $invoice->subtotal,
                'tax_rate_bps' => (int) $invoice->tax_rate_bps,
                'tax_cents' => (int) $invoice->tax_amount,
                'total_ttc_cents' => (int) $invoice->amount,
            ],
        ];
    }
}
