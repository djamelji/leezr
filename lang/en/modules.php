<?php

return [
    'pricing_undetermined_with_subscriptions' => 'This module has active subscriptions: it cannot move to a pricing the billing cannot compute.',
    // ADR-821 — module dependencies
    'dependency_not_covered' => 'Inconsistent offer: ":module" is offered in the :plan plan, but the module it depends on (":dependency") is not at the same level. Include the dependency first.',
    'dependency_inconsistent' => 'These modules have inconsistent dependencies (cycle or unknown module).',
    'compatibility_in_use' => '":module" is still active in companies of this business: it stays compatible.',
    // RC — Workforce activation guarded by the Market's validated referentials
    'workforce_market_not_ready' => 'Workforce is not available yet for the :market market: its referentials (working-time rules, leave types) are not validated.',
    // ADR-950.1 — a refused call on an inactive module, said in the person's language (never a raw key)
    'inactive_for_company' => 'This feature is not activated for your company: activate it in Settings › Features.',
    // ADR-951 — a paid activation needs a complete billing identity
    'billing_identity_required' => 'Before activating a paid option, complete your company\'s billing identity (billing address and e-mail) in Settings › Company profile: the invoice must carry them.',
    // ADR-952 — deferred payment is reserved to companies authorised by Platform
    'deferred_payment_not_allowed' => 'Deferred payment is not authorised for this company. Contact the Leezr administration or use an available payment method.',
    // ADR-964.5 (R16) — a paid activation is a billing act
    'billing_permission_required' => 'This option is paid: activating it commits a company expense and requires the « Manage billing » permission. Ask someone who has it.',
    // ADR-970.3 — activation / deactivation refusals in the person's language, naming the feature (never a technical key)
    // MF-3A — server-side financial consent of a paid activation (quote fingerprint)
    'consent' => [
        'quote_required' => 'This activation has a cost: confirm its quote first.',
        'quote_changed' => 'The price of this activation changed since the quote was shown. Nothing was activated or billed: check the new quote.',
    ],
    // MF-3A — signup offer : one commercial authority, consent to every paid term, no silent refusal
    'signup' => [
        'unavailable' => 'The option “:module” is not offered at signup for this trade and plan.',
        'plan_required' => 'The option “:module” needs a higher plan.',
        'market_not_ready' => 'The option “:module” is not available in your country yet.',
        'paid_requirement_not_chosen' => 'The option “:required_by” needs “:module”, which is paid: tick it too to accept its price.',
        'quote_changed' => 'The terms of your signup changed since they were shown. Check the new summary before confirming.',
        'quote_required' => 'Confirm the summary of your signup before submitting it.',
        'activation_refused' => 'The option “:module” could not be activated: :reason Nothing was created.',
    ],
    'activation' => [
        'not_available' => 'The « :module » feature is not available at the moment.',
        'not_commercialisable' => 'The « :module » feature is not offered for purchase at the moment.',
        'pricing_undetermined' => 'The price of the « :module » feature cannot be computed at the moment: it is not offered for purchase. Contact us for a quote.',
        'plan_required' => 'The « :module » feature requires a higher plan.',
        'incompatible_jobdomain' => 'The « :module » feature is not available for your industry.',
        'not_in_plan' => 'The « :module » feature is not included in your plan.',
        'unknown_module' => 'This feature does not exist or is no longer offered.',
        'dependency_unavailable' => '« :module » needs « :required », which is not available for your company.',
        'dependency_not_commercialisable' => '« :module » needs « :required », which is not offered for purchase at the moment.',
        'enabled' => 'Feature activated.',
        'disabled' => 'Feature deactivated.',
        'core_cannot_be_disabled' => 'This feature is part of the Leezr foundation: it cannot be deactivated.',
        'has_dependents' => 'Other active features need this one: deactivate them first, or deactivate them all together.',
        'core_dependent' => 'A Leezr foundation feature needs this one: it cannot be deactivated.',
    ],
    // P3-a — the module lifecycle (scheduled activation / deactivation)
    'lifecycle' => [
        'scheduled_deactivate' => 'The deactivation is scheduled: the feature stays available until the planned date.',
        'scheduled_activate' => 'The activation is scheduled for the chosen date.',
        'lifecycle_pending' => 'An activation or deactivation is already scheduled for this feature: cancel it first.',
        'date_in_past' => 'Choose a future date.',
        'billed_follows_billing' => 'A paid option is deactivated at the end of the paid period, or right away: not at a chosen date.',
        'already_active' => 'This feature is already active.',
        'no_pending_lifecycle' => 'Nothing is scheduled for this feature.',
        'failed_reason' => [
            'dependents_changed' => 'other features now depend on it.',
            'price_changed' => 'the price changed since it was scheduled.',
            'default' => 'the conditions were no longer met.',
        ],
        'action' => ['activate' => 'activation', 'deactivate' => 'deactivation'],
    ],
];
