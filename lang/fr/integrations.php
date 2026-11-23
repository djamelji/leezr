<?php

// ADR-871 — public API / integrations messages.
return [
    'scopes_required' => 'Choisissez au moins une autorisation.',
    'unknown_scope' => 'Autorisation inconnue : :scope.',
    'scope_beyond_rights' => 'Vous ne détenez pas le droit derrière :scope : impossible de le déléguer.',
    'sensitive_reason_required' => 'Indiquez le motif et la base légale pour ces données.',
    'client_quota' => 'Votre offre permet :max compte(s) de service actif(s).',
    'unknown_event' => 'Événement inconnu : :event.',
    'event_beyond_rights' => 'Vous ne détenez pas le droit pour l\'événement :event.',
    'events_required' => 'Choisissez au moins un événement.',
    'url_blocked' => 'Adresse refusée : :reason',
    'provider_unavailable' => 'Ce fournisseur n\'est pas disponible (accès partenaire non obtenu ou transport non livré).',
    'csv_needs_external_id' => 'Le fichier doit contenir une colonne external_id (et de préférence email).',
    'run_not_pending' => 'Cette exécution n\'attend plus de confirmation.',
    'volume_guard' => 'Plus de 20 % des liens existants changeraient : confirmez explicitement après vérification.',
    'bad_resolution' => 'Résolution impossible.',
    'ssrf' => [
        'credentials_in_url' => 'pas d\'identifiants dans l\'adresse',
        'denied_host' => 'domaine interdit par la plateforme',
        'https_required' => 'HTTPS obligatoire',
        'internal_address' => 'adresse interne ou réservée',
        'invalid_url' => 'adresse invalide',
        'port_not_allowed' => 'port non autorisé (443 ou 8443)',
        'unresolvable_host' => 'domaine introuvable',
    ],
];
