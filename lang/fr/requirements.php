<?php

return [
    // ADR-792 — exigences par poste (mode parallèle).
    'invalid_state' => "État d'exigence invalide.",
    'imperative_locked' => 'Cette exigence est imposée par une règle obligatoire : elle ne peut pas être retirée.',
    'unknown_definition' => 'Information ou document introuvable dans votre catalogue.',
    'unknown_position' => 'Poste introuvable dans votre entreprise.',
    'authority_unknown' => 'Mode de calcul inconnu.',
    'authority_losses' => ':n justificatif(s) ne seraient plus demandés : reprenez-les sur les postes concernés ou confirmez explicitement.',
    'position_required' => 'Choisissez un poste pour voir sa proposition de reprise.',
    'forbidden_section' => 'Vous ne pouvez pas modifier cette partie.',
    'module_not_active' => "Ce module n'est pas actif pour votre entreprise : ses propositions ne peuvent pas être adoptées.",
    'unknown_proposal' => "Proposition inconnue.",
    'apply_requires_position_authority' => 'Les exigences de ce poste ne s\'appliquent pas encore : votre société calcule toujours les pièces par rôle d\'accès. Basculez le calcul par poste avant de les appliquer aux personnes en place.', // ADR-819
    // ADR-955 (lot C)
    'no_recommendation' => "Aucune pièce recommandée par votre métier n'est disponible.",
    'recommended_needs_position_authority' => "Ces pièces sont exigées par poste : passez d'abord le calcul des exigences « par poste ».",
];
