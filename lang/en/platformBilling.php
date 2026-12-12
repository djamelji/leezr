<?php

// ADR-962.49 (F1) — server messages of platform billing
return [
    'approval' => [
        'missingContractedPrice' => 'This request has no recorded contracted price : it cannot be approved without an established price. Confirm the subscription price first (Billing › Tariff review).',
    ],
    // ADR-971 — payment disputes
    'dispute_not_lost' => 'Only a lost dispute can have its recoverable amount written off.',
    'dispute_no_claim' => 'This dispute leaves no recoverable amount to write off.',
    'dispute_double_loss' => 'The write-off would exceed the amount invoiced once credit notes and losses already recognised are deducted: human review required.',
    'dispute_currency_review' => 'The dispute\'s settlement currency differs from the invoice\'s: no rate is invented, human review required.',
    'dispute_claim_written_off' => 'Dispute recoverable amount written off.',
];
