<?php

return [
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
];
