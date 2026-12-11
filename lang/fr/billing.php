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
    // Billing Lot 6a-bis — why a paid period could not start (DeferredPaymentPolicy reason)
    'first_period_refused' => [
        'billing_identity_required' => 'Complétez l\'identité de facturation de votre entreprise (adresse, code postal, ville, e-mail de facturation) pour souscrire cette offre.',
        'company_suspended' => 'Votre entreprise est suspendue : aucune nouvelle souscription n\'est possible.',
        'financial_freeze' => 'La facturation de votre entreprise est gelée : aucune nouvelle souscription n\'est possible.',
        'overdue_invoice' => 'Une facture échue reste à régler : réglez-la pour souscrire cette offre.',
        'deferred_disabled' => 'Le paiement à échéance n\'est pas proposé : un règlement immédiat est nécessaire (crédit prépayé insuffisant).',
        'override_deny' => 'Le paiement à échéance n\'est pas ouvert à votre entreprise : un règlement immédiat est nécessaire (crédit prépayé insuffisant).',
        'manual_not_authorised' => 'Le paiement à échéance doit être autorisé par Leezr : un règlement immédiat est nécessaire (crédit prépayé insuffisant).',
        'criteria_not_configured' => 'Le paiement à échéance n\'est pas disponible pour le moment : un règlement immédiat est nécessaire (crédit prépayé insuffisant).',
        'insufficient_history' => 'Le paiement à échéance sera disponible après une première période réglée : un règlement immédiat est nécessaire (crédit prépayé insuffisant).',
        'limit_not_configured' => 'Le paiement à échéance n\'est pas disponible pour le moment : un règlement immédiat est nécessaire (crédit prépayé insuffisant).',
        'outstanding_limit' => 'Le montant restant dû de votre entreprise atteint le plafond autorisé : un règlement immédiat est nécessaire (crédit prépayé insuffisant).',
    ],
    'spend_in_progress' => 'Une autre opération de facturation de votre entreprise est en cours : réessayez dans quelques instants.', // Billing Lot 6a — spend lock busy
];
