<?php

return [
    // Billing audit C3 (2026-12-11)
    'payment_method_not_allowed' => 'This payment method is not offered for your company.',
    'price_increase_requires_notice' => 'A price increase never applies immediately: it takes effect at the first renewal after the :days-day notice.',
    'checkout_use_plan_change' => 'Your company already has a running subscription: change plan from the Subscription page.', // ADR-962.89
    'refund_default_reason' => 'Refund', // ADR-962.97 — public wording of a refund credit note without a communicable reason
    'wallet_spend_released' => 'Balance given back after an unfinished payment', // ADR-964.2
    'wallet_adjustment' => 'Balance adjustment', // ADR-962.95 — never the operator's internal reason
    'plan_change_use_flow' => 'Plan changes go through the Subscription page (preview, proration and invoice).', // ADR-962.93
    'storage_quota_exceeded' => 'Your plan\'s storage is full: upgrade or delete documents to upload new ones.', // ADR-962.93
    // Billing Lot 6a-bis — why a paid period could not start (DeferredPaymentPolicy reason)
    'first_period_refused' => [
        'billing_identity_required' => 'Complete your company billing identity (address, postal code, city, billing email) to subscribe to this plan.',
        'company_suspended' => 'Your company is suspended: no new subscription is possible.',
        'financial_freeze' => 'Your company billing is frozen: no new subscription is possible.',
        'overdue_invoice' => 'An overdue invoice remains unpaid: settle it to subscribe to this plan.',
        'deferred_disabled' => 'Payment on due date is not offered: an immediate settlement is required (insufficient prepaid credit).',
        'override_deny' => 'Payment on due date is not open to your company: an immediate settlement is required (insufficient prepaid credit).',
        'manual_not_authorised' => 'Payment on due date must be authorised by Leezr: an immediate settlement is required (insufficient prepaid credit).',
        'criteria_not_configured' => 'Payment on due date is not available at the moment: an immediate settlement is required (insufficient prepaid credit).',
        'insufficient_history' => 'Payment on due date becomes available after a first settled period: an immediate settlement is required (insufficient prepaid credit).',
        'limit_not_configured' => 'Payment on due date is not available at the moment: an immediate settlement is required (insufficient prepaid credit).',
        'outstanding_limit' => 'Your company\'s outstanding amount reaches the authorised limit: an immediate settlement is required (insufficient prepaid credit).',
    ],
    'spend_in_progress' => 'Another billing operation of your company is in progress: try again in a moment.', // Billing Lot 6a — spend lock busy
    'platform_plan_change' => [ // ADR-964.1 (E)
        'gesture_scheduled' => 'This change applies at renewal: nothing is due now, so there is nothing to offer. For a payment exception, choose a derogation.',
        'concession_forbidden' => 'A commercial gesture or a derogation requires the billing management permission.',
        'payment_required' => 'This company cannot defer the :amount supplement. It can pay it from its Billing page; otherwise choose a commercial gesture or a derogation, with a reason.',
    ],
    'spend_intent' => [ // Billing Lot 6b — immediate settlement
        'payment_required' => 'This plan change needs the supplement to be paid now: your current plan is kept until the payment is confirmed.',
        'spend_already_in_progress' => 'A payment is already in progress for this module: complete it or wait for its outcome before starting another one.',
        'already_active' => 'Your payment is recorded; this module was already active, Leezr is regularising it.',
        'nothing_to_settle' => 'There is nothing to settle for this activation.',
        'quote_changed' => 'The amount has changed since your quote: check the new amount and accept it again.',
        'immediate_settlement_not_needed' => 'No immediate settlement is needed: the activation can be done directly.',
        'immediate_settlement_unavailable' => 'Immediate card settlement is not available right now.',
        'not_commercialisable' => 'This feature is not offered for purchase at the moment: no payment is requested.',
        'dependency_not_commercialisable' => 'This feature needs another one that is not offered for purchase at the moment: no payment is requested.',
        'provider_unavailable' => 'The payment service is not responding: try again in a moment. Nothing was charged.',
        'wallet_insufficient' => 'Your prepaid credit no longer covers this amount: nothing was activated or charged.',
        'activation_pending' => 'Your payment is recorded; the activation is being completed.',
        'company_suspended' => 'Your payment is recorded, but the activation is blocked while the account is suspended.',
        'financial_freeze' => 'Your payment is recorded, but the activation is blocked by a financial freeze.',
        'scope_changed' => 'Your payment is recorded; the activation requires a check by Leezr.',
        'activation_refused' => 'Your payment is recorded; the activation did not complete and will be retried automatically.',
        'billing_identity_required' => 'First complete the company\'s billing identity.',
    ],
    // ADR-964.1 — a paid plan without trial : the billing identity is required at signup
    'registration_identity_required' => 'Required to invoice your subscription, paid today.',
    // ADR-964.4 — automatic reminders
    'reminders' => [
        'greeting' => 'Hello :name,',
        'due_soon' => [
            'subject' => 'Invoice :number: :amount due by :date',
            'line' => 'Your invoice :number of :amount is due on :date. You can pay it now from your Billing page.',
            'action' => 'View my invoices',
            'footer' => 'If you have already paid it, please ignore this message.',
        ],
        'identity' => [
            'subject' => 'Complete your billing identity before your trial ends',
            'line' => 'Your trial ends on :date. So that your first invoice is correct, complete your company\'s billing address and e-mail.',
            'action' => 'Complete my profile',
        ],
    ],
];
