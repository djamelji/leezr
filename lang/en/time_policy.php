<?php

// ADR-870 — time-tracking policy messages.
return [
    'mode_c_no_clock' => 'Your time is not tracked by individual clocking: no punch is expected.',
    'mode_b_declare' => 'Your time is tracked by the day: confirm your day instead of clocking.',
    'channel_not_allowed' => 'Clocking via :channel is not allowed by your time policy.',
    'position_required' => 'Your position is needed to clock from the app (:why). You can also scan the site QR code or request a correction.',
    'bad_scope' => 'Unknown scope.',
    'reason_required' => 'Give the reason for this individual exception.',
    'no_past' => 'A policy never applies retroactively: choose today or a future date.',
    'name_required' => 'Name the policy.',
    'bad_mode' => 'Unknown mode.',
    'mode_c_needs_substitute' => 'The « no individual clocking » mode needs a substitution mechanism accepted by your market.',
    'bad_channel' => 'Unknown channel.',
    'bad_geo' => 'Unknown geolocation setting.',
    'geo_justification_required' => 'Required geolocation must be justified in writing (the justification is shown to employees).',
    'bad_validation' => 'Unknown validation mode.',
    'no_future_day' => 'A future day cannot be confirmed.',
    'not_mode_b' => 'Your time policy does not track this day by the day.',
    'bad_kind' => 'Day type not allowed by your policy.',
    'too_late' => 'This day is too old to be declared (limit: :days days). Ask your manager for a correction.',
    'bad_site_qr' => 'This site QR code is not valid (outdated poster or another company).',
    'already_decided' => 'This day has already been handled.',
    'channels' => [
        'web' => 'browser',
        'mobile' => 'app',
        'qr' => 'site QR code',
        'kiosk' => 'kiosk',
        'whatsapp' => 'WhatsApp',
        'telegram' => 'Telegram',
    ],
];
