<?php

return [
    // ADR-821 — dépendances des modules
    'dependency_not_covered' => 'Offre incohérente : « :module » est proposé dans l\'offre :plan, mais le module dont il dépend (« :dependency ») ne l\'est pas au même niveau. Incluez d\'abord la dépendance.',
    'dependency_inconsistent' => 'Les dépendances de ces modules sont incohérentes (cycle ou module inconnu).',
    'compatibility_in_use' => '« :module » est encore actif dans des sociétés de ce métier : il reste compatible.',
    // RC — Workforce activation guarded by the Market's validated referentials
    'workforce_market_not_ready' => 'Workforce n\'est pas encore disponible pour le marché :market : ses référentiels (règles de temps de travail, types de congés) ne sont pas validés.',
    // ADR-950.1 — a refused call on an inactive module, said in the person's language (never a raw key)
    'inactive_for_company' => 'Cette fonctionnalité n\'est pas activée pour votre entreprise : activez-la dans Réglages › Fonctionnalités.',
    // ADR-951 — a paid activation needs a complete billing identity
    'billing_identity_required' => 'Avant d\'activer une option payante, complétez l\'identité de facturation de votre entreprise (adresse et e-mail de facturation) dans Réglages › Profil de l\'entreprise : la facture doit les porter.',
    // ADR-952 — deferred payment is reserved to companies authorised by Platform
    'deferred_payment_not_allowed' => 'Le paiement différé n\'est pas autorisé pour cette entreprise. Contactez l\'administration Leezr ou utilisez un moyen de paiement disponible.',
    // ADR-964.5 (R16) — a paid activation is a billing act
    'billing_permission_required' => 'Cette option est payante : son activation engage une dépense de l\'entreprise et demande le droit « Gérer la facturation ». Demandez-la à une personne qui le possède.',
];
