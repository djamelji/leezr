<?php

// ADR-970.3 — a refusal of the Company access layer, in the person's language. Never a permission or module key : the
// technical detail stays in the `debug` block (debug environments only).
return [
    'surface_restricted' => 'Cet espace est réservé aux rôles de gestion de votre entreprise.',
    'permission_required' => 'Votre rôle ne permet pas cette action. Demandez l\'accès à un administrateur de votre entreprise.',
    'administrative_required' => 'Cette action demande un rôle d\'administration dans votre entreprise.',
    'denied' => 'Accès refusé.',
];
