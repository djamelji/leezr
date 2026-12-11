<?php

return [
    // Billing audit C3 (2026-12-11)
    'payment_method_not_allowed' => "Ce moyen de paiement n'est pas proposé pour votre entreprise.",
    'price_increase_requires_notice' => "Une hausse de tarif ne s'applique jamais immédiatement : elle prend effet au premier renouvellement après le préavis de :days jours.",
    'checkout_use_plan_change' => 'Votre entreprise a déjà un abonnement en cours : changez d\'offre depuis la page Abonnement.', // ADR-962.89
    'refund_default_reason' => 'Remboursement', // ADR-962.97 — public wording of a refund credit note without a communicable reason
    'wallet_adjustment' => 'Régularisation de votre solde', // ADR-962.95 — never the operator's internal reason
    'plan_change_use_flow' => 'Le changement d\'offre se fait depuis la page Abonnement (aperçu, prorata et facture).', // ADR-962.93
    'storage_quota_exceeded' => 'Espace de stockage de votre offre atteint : passez à une offre supérieure ou supprimez des documents pour en déposer de nouveaux.', // ADR-962.93
];
