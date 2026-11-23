<?php

// ADR-869 — shift swap business messages.
return [
    'unknown_type' => 'Type de demande inconnu.',
    'target_invalid' => 'Ce collègue ne peut pas recevoir ce créneau.',
    'target_shift_required' => 'Choisissez le créneau du collègue à échanger.',
    'target_not_available' => 'Ce collègue n\'est pas disponible sur ce créneau.',
    'already_open' => 'Une demande est déjà en cours pour ce créneau.',
    'not_yours' => 'Cette demande ne vous concerne pas.',
    'only_future_published' => 'Seul un créneau publié et à venir peut être cédé ou échangé.',
    'already_replaced' => 'Ce créneau a déjà été remplacé.',
    'bad_status' => 'Action impossible pour une demande « :status ».',
    'invariant_refused' => 'Le planning refuse ce changement : :reason',
    'outside_perimeter' => 'Ces collaborateurs ne sont pas tous les deux dans votre périmètre.',
    'statuses' => [
        'proposed' => 'proposée',
        'accepted' => 'acceptée',
        'applied' => 'appliquée',
        'declined' => 'refusée par le collègue',
        'rejected' => 'refusée',
        'cancelled' => 'annulée',
        'needs_review' => 'à revoir',
    ],
];
