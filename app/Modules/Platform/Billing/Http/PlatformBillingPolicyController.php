<?php

namespace App\Modules\Platform\Billing\Http;

use App\Core\Billing\PlatformBillingPolicy;
use App\Modules\Platform\Billing\UseCases\UpdateBillingPolicyUseCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ADR-135 D0: Singleton billing policy governance.
 *
 * GET  — read current policy state
 * PUT  — update with hard validation + audit diff
 *
 * Requires manage_billing permission.
 */
class PlatformBillingPolicyController
{
    private const UPGRADE_TIMING = ['immediate', 'end_of_period', 'end_of_trial'];
    private const DOWNGRADE_TIMING = ['immediate', 'end_of_period'];
    private const INTERVAL_CHANGE_TIMING = ['immediate', 'end_of_period'];
    private const PRORATION_STRATEGY = ['day_based', 'none'];
    private const TAX_MODE = ['none', 'exclusive', 'inclusive'];
    // Billing Lot 6 D4 — only the actions the dunning EXECUTES are offered : downgrade_to_starter and read_only were
    // accepted but did nothing (the unpaid company kept its full service). They return once designed and implemented.
    private const FAILURE_ACTION = ['suspend'];
    // ADR-952 : « monthly » (own cycle per add-on) needs a dedicated renewal engine — refused until it exists
    private const ADDON_BILLING_INTERVAL = ['plan_aligned'];
    private const ADDON_DEACTIVATION_TIMING = ['immediate', 'end_of_period'];
    private const BILLING_INTERVALS = ['monthly', 'yearly'];
    private const TRIAL_PLAN_CHANGE_BEHAVIOR = ['continue_trial', 'end_trial'];
    private const TRIAL_CHARGE_TIMING = ['end_of_trial']; // ADR-964.1 — a free trial is never charged before its end
    private const SEPA_FIRST_FAILURE_ACTION = ['suspend', 'dunning'];

    public function show(): JsonResponse
    {
        return response()->json([
            'policy' => PlatformBillingPolicy::instance(),
        ]);
    }

    public function update(Request $request, UpdateBillingPolicyUseCase $useCase): JsonResponse
    {
        $validated = $request->validate([
            // Wallet
            'allow_negative_wallet' => ['sometimes', 'boolean'],
            'auto_apply_wallet_credit' => ['sometimes', 'boolean'],

            // Plan change timing
            'upgrade_timing' => ['sometimes', 'string', Rule::in(self::UPGRADE_TIMING)],
            'downgrade_timing' => ['sometimes', 'string', Rule::in(self::DOWNGRADE_TIMING)],
            'interval_change_timing' => ['sometimes', 'string', Rule::in(self::INTERVAL_CHANGE_TIMING)],
            'proration_strategy' => ['sometimes', 'string', Rule::in(self::PRORATION_STRATEGY)],

            // Dunning
            'grace_period_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'max_retry_attempts' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'retry_intervals_days' => ['sometimes', 'array'],
            'retry_intervals_days.*' => ['integer', 'min:1', 'max:90'],
            'failure_action' => ['sometimes', 'string', Rule::in(self::FAILURE_ACTION)],

            // Invoice
            'invoice_due_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'invoice_prefix' => ['sometimes', 'string', 'max:10', 'regex:/^[A-Z0-9\-]+$/'],
            'invoice_next_number' => ['sometimes', 'integer', 'min:1'],
            'credit_note_prefix' => ['sometimes', 'string', 'max:10', 'regex:/^[A-Z0-9\-]+$/'],
            'credit_note_next_number' => ['sometimes', 'integer', 'min:1'],

            // Tax
            'tax_mode' => ['sometimes', 'string', Rule::in(self::TAX_MODE)],
            'default_tax_rate_bps' => ['sometimes', 'integer', 'min:0', 'max:10000'],

            // Addon
            'addon_billing_interval' => ['sometimes', 'string', Rule::in(self::ADDON_BILLING_INTERVAL)],
            'addon_deactivation_timing' => ['sometimes', 'string', Rule::in(self::ADDON_DEACTIVATION_TIMING)],

            // Operational
            'trial_expiry_notification_days' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'invoice_due_reminder_days' => ['sometimes', 'integer', 'min:0', 'max:30'], // ADR-964.4 — 0 = no reminder
            'price_change_notice_days' => ['sometimes', 'integer', 'min:0', 'max:180'], // ADR-962.88
            'payment_method_expiry_check_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'reconciliation_lookback_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'default_billing_interval' => ['sometimes', 'string', Rule::in(self::BILLING_INTERVALS)],

            // Trial
            'trial_plan_change_behavior' => ['sometimes', 'string', Rule::in(self::TRIAL_PLAN_CHANGE_BEHAVIOR)],
            'trial_requires_payment_method' => ['sometimes', 'boolean'],
            'trial_charge_timing' => ['sometimes', 'string', Rule::in(self::TRIAL_CHARGE_TIMING)],

            // Deferred payment (Billing Lot 6a) — the limit has three explicit states : null (not configured), cents
            // (0 = no new exposure), unlimited (its own flag)
            'deferred_payment_mode' => ['sometimes', 'string', Rule::in(\App\Core\Billing\DeferredPaymentPolicy::MODES)],
            'deferred_min_age_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'deferred_max_outstanding_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000'],
            'deferred_outstanding_unlimited' => ['sometimes', 'boolean'],

            // Approval (Billing Lot 6 D3 — sent by the Settings screen but missing here : silently dropped, never saved)
            'admin_approval_required' => ['sometimes', 'boolean'],

            // SEPA (ADR-325)
            'allow_sepa' => ['sometimes', 'boolean'],
            'sepa_requires_trial' => ['sometimes', 'boolean'],
            'sepa_first_failure_action' => ['sometimes', 'string', Rule::in(self::SEPA_FIRST_FAILURE_ACTION)],
        ]);

        $policy = $useCase->execute($validated);

        PlatformBillingPolicy::clearCache();

        return response()->json([
            'message' => 'Billing policy updated.',
            'policy' => $policy,
        ]);
    }
}
