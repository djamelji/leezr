<?php

// ADR-970.3 — a refusal of the Company access layer, in the person's language. Never a permission or module key : the
// technical detail stays in the `debug` block (debug environments only).
return [
    'surface_restricted' => 'This area is reserved for your company\'s management roles.',
    'permission_required' => 'Your role does not allow this action. Ask an administrator of your company for access.',
    'administrative_required' => 'This action requires an administration role in your company.',
    'denied' => 'Access denied.',
];
