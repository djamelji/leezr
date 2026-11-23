<?php

// ADR-889 — honest states of a local environment being upgraded / a server error (details stay in the logs).
return [
    'schema_pending' => 'Upgrade pending: this feature becomes available once the migrations are applied.',
    'server_error' => 'A technical error occurred. Reference: :ref',
];
