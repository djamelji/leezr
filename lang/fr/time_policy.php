<?php

// ADR-870 — time-tracking policy messages.
return [
    'mode_c_no_clock' => 'Votre temps n\'est pas suivi par pointage individuel : aucun pointage n\'est attendu.',
    'mode_b_declare' => 'Votre temps est suivi à la journée : confirmez votre journée au lieu de pointer.',
    'channel_not_allowed' => 'Le pointage par :channel n\'est pas autorisé par votre politique de temps.',
    'position_required' => 'Votre position est nécessaire pour pointer depuis l\'application (:why). Vous pouvez aussi scanner le QR code du site ou demander une correction.',
    'bad_scope' => 'Portée inconnue.',
    'reason_required' => 'Indiquez le motif de cette exception individuelle.',
    'no_past' => 'Une politique ne s\'applique jamais rétroactivement : choisissez aujourd\'hui ou une date future.',
    'name_required' => 'Donnez un nom à la politique.',
    'bad_mode' => 'Mode inconnu.',
    'mode_c_needs_substitute' => 'Le mode « sans pointage individuel » exige un mécanisme de substitution accepté par votre marché.',
    'bad_channel' => 'Canal inconnu.',
    'bad_geo' => 'Réglage de géolocalisation inconnu.',
    'geo_justification_required' => 'La géolocalisation requise doit être justifiée par écrit (la justification est affichée aux salariés).',
    'bad_validation' => 'Mode de validation inconnu.',
    'no_future_day' => 'On ne confirme pas une journée à venir.',
    'not_mode_b' => 'Votre politique de temps ne prévoit pas de suivi à la journée ce jour-là.',
    'bad_kind' => 'Type de journée non autorisé par votre politique.',
    'too_late' => 'Ce jour est trop ancien pour être déclaré (délai : :days jours). Demandez une correction à votre responsable.',
    'bad_site_qr' => 'Ce QR code de site n\'est pas valide (affiche périmée ou autre entreprise).',
    'already_decided' => 'Cette journée a déjà été traitée.',
    'channels' => [
        'web' => 'navigateur',
        'mobile' => 'application',
        'qr' => 'QR code du site',
        'kiosk' => 'borne',
        'whatsapp' => 'WhatsApp',
        'telegram' => 'Telegram',
    ],
];
