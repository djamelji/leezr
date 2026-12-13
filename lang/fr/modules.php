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
    // ADR-970.3 — activation / deactivation refusals in the person's language, naming the feature (never a technical key)
    'activation' => [
        'not_available' => 'La fonctionnalité « :module » n\'est pas disponible actuellement.',
        'not_commercialisable' => 'La fonctionnalité « :module » n\'est pas proposée à l\'achat pour le moment.',
        'plan_required' => 'La fonctionnalité « :module » demande une offre supérieure.',
        'incompatible_jobdomain' => 'La fonctionnalité « :module » n\'est pas disponible pour votre métier.',
        'not_in_plan' => 'La fonctionnalité « :module » n\'est pas incluse dans votre offre.',
        'unknown_module' => 'Cette fonctionnalité n\'existe pas ou n\'est plus proposée.',
        'dependency_unavailable' => '« :module » a besoin de « :required », qui n\'est pas disponible pour votre entreprise.',
        'enabled' => 'Fonctionnalité activée.',
        'disabled' => 'Fonctionnalité désactivée.',
        'core_cannot_be_disabled' => 'Cette fonctionnalité fait partie du socle de Leezr : elle ne peut pas être désactivée.',
        'has_dependents' => 'D\'autres fonctionnalités actives ont besoin de celle-ci : désactivez-les d\'abord, ou désactivez l\'ensemble.',
        'core_dependent' => 'Une fonctionnalité du socle de Leezr a besoin de celle-ci : elle ne peut pas être désactivée.',
    ],
    // P3-a — the module lifecycle (scheduled activation / deactivation)
    'lifecycle' => [
        'scheduled_deactivate' => 'La désactivation est programmée : la fonctionnalité reste disponible jusqu\'à la date prévue.',
        'scheduled_activate' => 'L\'activation est programmée à la date choisie.',
        'lifecycle_pending' => 'Une activation ou une désactivation est déjà programmée pour cette fonctionnalité : annulez-la d\'abord.',
        'date_in_past' => 'Choisissez une date à venir.',
        'billed_follows_billing' => 'Une option payante se désactive à la fin de la période payée, ou tout de suite : pas à une date choisie.',
        'already_active' => 'Cette fonctionnalité est déjà active.',
        'no_pending_lifecycle' => 'Rien n\'est programmé pour cette fonctionnalité.',
        'failed_reason' => [
            'dependents_changed' => 'd\'autres fonctionnalités en dépendent désormais.',
            'price_changed' => 'le prix a changé depuis la programmation.',
            'default' => 'les conditions n\'étaient plus réunies.',
        ],
        'action' => ['activate' => 'activation', 'deactivate' => 'désactivation'],
    ],
];
