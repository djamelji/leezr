<?php

return [
    // Billing audit C3 (2026-12-11)
    'payment_method_not_allowed' => 'This payment method is not offered for your company.',
    'price_increase_requires_notice' => 'A price increase never applies immediately: it takes effect at the first renewal after the :days-day notice.',
    'checkout_use_plan_change' => 'Your company already has a running subscription: change plan from the Subscription page.', // ADR-962.89
    'refund_default_reason' => 'Refund', // ADR-962.97 — public wording of a refund credit note without a communicable reason
    'wallet_adjustment' => 'Balance adjustment', // ADR-962.95 — never the operator's internal reason
    'plan_change_use_flow' => 'Plan changes go through the Subscription page (preview, proration and invoice).', // ADR-962.93
    'storage_quota_exceeded' => 'Your plan\'s storage is full: upgrade or delete documents to upload new ones.', // ADR-962.93
];
