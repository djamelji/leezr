<?php

// ADR-871 — public API / integrations messages.
return [
    'scopes_required' => 'Choose at least one permission.',
    'unknown_scope' => 'Unknown permission: :scope.',
    'scope_beyond_rights' => 'You do not hold the right behind :scope: it cannot be delegated.',
    'sensitive_reason_required' => 'Give the reason and legal basis for this data.',
    'client_quota' => 'Your plan allows :max active service account(s).',
    'unknown_event' => 'Unknown event: :event.',
    'event_beyond_rights' => 'You do not hold the right for the event :event.',
    'events_required' => 'Choose at least one event.',
    'url_blocked' => 'Address refused: :reason',
    'provider_unavailable' => 'This provider is not available (no partner access or transport not delivered).',
    'csv_needs_external_id' => 'The file must contain an external_id column (and preferably email).',
    'run_not_pending' => 'This run no longer awaits confirmation.',
    'volume_guard' => 'More than 20 % of the existing links would change: confirm explicitly after review.',
    'bad_resolution' => 'Resolution not possible.',
    'ssrf' => [
        'credentials_in_url' => 'no credentials in the address',
        'denied_host' => 'domain denied by the platform',
        'https_required' => 'HTTPS required',
        'internal_address' => 'internal or reserved address',
        'invalid_url' => 'invalid address',
        'port_not_allowed' => 'port not allowed (443 or 8443)',
        'unresolvable_host' => 'unknown domain',
    ],
];
