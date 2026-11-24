<?php

// ADR-873
return [
    'no_future' => 'An expense cannot be in the future.',
    'too_old' => 'Expense too old (more than 90 days).',
    'bad_category' => 'Unknown category.',
    'bad_amount' => 'Invalid amount.',
    'not_cancellable' => 'This expense can no longer be cancelled.',
    'already_decided' => 'This expense was already handled.',
    'reason_required' => 'Give the reason for the refusal.',
    // ADR-898 — receipts (antivirus pipeline)
    'receipt_unavailable' => 'Receipt unavailable: no antivirus analysis is configured on this environment. The expense can still be declared without an attachment.',
    'receipt_not_editable' => 'A receipt can only be added to one of your pending expenses.',
    'receipt_infected' => 'File refused: the antivirus analysis found a threat. It was deleted.',
    'receipt_scan_failed' => 'Antivirus analysis unavailable right now: the file was not kept. Try again later.',
];
