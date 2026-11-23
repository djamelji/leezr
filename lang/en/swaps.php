<?php

// ADR-869 — shift swap business messages.
return [
    'unknown_type' => 'Unknown request type.',
    'target_invalid' => 'This colleague cannot take this shift.',
    'target_shift_required' => 'Choose the colleague\'s shift to exchange.',
    'target_not_available' => 'This colleague is not available on this shift.',
    'already_open' => 'A request is already open for this shift.',
    'not_yours' => 'This request does not concern you.',
    'only_future_published' => 'Only a published upcoming shift can be given away or exchanged.',
    'already_replaced' => 'This shift has already been replaced.',
    'bad_status' => 'This action is not possible for a \':status\' request.',
    'invariant_refused' => 'The planning refuses this change: :reason',
    'outside_perimeter' => 'Both employees are not in your perimeter.',
    'statuses' => [
        'proposed' => 'proposed',
        'accepted' => 'accepted',
        'applied' => 'applied',
        'declined' => 'declined by the colleague',
        'rejected' => 'rejected',
        'cancelled' => 'cancelled',
        'needs_review' => 'to review',
    ],
];
