<?php

return [
    // Billing audit C3 (2026-12-11)
    'payment_method_not_allowed' => "Ce moyen de paiement n'est pas proposé pour votre entreprise.",
    'price_increase_requires_notice' => "Une hausse de tarif ne s'applique jamais immédiatement : elle prend effet au premier renouvellement après le préavis de :days jours.",
    'checkout_use_plan_change' => 'Votre entreprise a déjà un abonnement en cours : changez d\'offre depuis la page Abonnement.', // ADR-962.89
    'refund_default_reason' => 'Remboursement', // ADR-962.97 — public wording of a refund credit note without a communicable reason
    'wallet_spend_released' => 'Solde restitué après un paiement non abouti', // ADR-964.2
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
    'platform_plan_change' => [ // ADR-964.1 (E)
        'gesture_scheduled' => 'Ce changement s\'applique au renouvellement : aucun supplément n\'est dû maintenant, il n\'y a rien à offrir. Pour une exception de paiement, choisissez la dérogation.',
        'concession_forbidden' => 'Un geste commercial ou une dérogation nécessite la permission de gestion de la facturation.',
        'payment_required' => 'Cette entreprise ne peut pas différer le supplément de :amount. Elle peut le régler depuis sa page Facturation ; sinon choisissez un geste commercial ou une dérogation, avec un motif.',
    ],
    'spend_intent' => [ // Billing Lot 6b — immediate settlement
        'payment_required' => 'Le changement d\'offre nécessite un règlement immédiat du supplément : votre offre actuelle est conservée jusqu\'à la confirmation du paiement.',
        'spend_already_in_progress' => 'Un paiement est déjà en cours pour ce module : terminez-le ou attendez son issue avant d\'en lancer un autre.',
        'already_active' => 'Votre paiement est enregistré ; ce module était déjà actif, Leezr régularise la situation.',
        'nothing_to_settle' => 'Il n\'y a rien à régler pour cette activation.',
        'quote_changed' => 'Le montant a changé depuis votre devis : vérifiez le nouveau montant et acceptez-le à nouveau.',
        'immediate_settlement_not_needed' => 'Ce règlement immédiat n\'est pas nécessaire : l\'activation peut se faire directement.',
        'immediate_settlement_unavailable' => 'Le règlement immédiat par carte n\'est pas disponible pour le moment.',
        'not_commercialisable' => 'Cette fonctionnalité n\'est pas proposée à l\'achat pour le moment : aucun paiement n\'est demandé.',
        'dependency_not_commercialisable' => 'Cette fonctionnalité a besoin d\'une autre qui n\'est pas proposée à l\'achat pour le moment : aucun paiement n\'est demandé.',
        'provider_unavailable' => 'Le service de paiement ne répond pas : réessayez dans quelques instants. Rien n\'a été prélevé.',
        'wallet_insufficient' => 'Votre crédit prépayé ne couvre plus ce montant : rien n\'a été activé ni prélevé.',
        'activation_pending' => 'Votre paiement est enregistré ; l\'activation est en cours de finalisation.',
        'company_suspended' => 'Votre paiement est enregistré, mais l\'activation est bloquée tant que le compte est suspendu.',
        'financial_freeze' => 'Votre paiement est enregistré, mais l\'activation est bloquée par un gel financier.',
        'scope_changed' => 'Votre paiement est enregistré ; l\'activation nécessite une vérification par Leezr.',
        'activation_refused' => 'Votre paiement est enregistré ; l\'activation n\'a pas abouti et sera reprise automatiquement.',
        'billing_identity_required' => 'Complétez d\'abord l\'identité de facturation de l\'entreprise.',
    ],
    // ADR-964.1 — a paid plan without trial : the billing identity is required at signup
    'registration_identity_required' => "Requis pour facturer votre abonnement payé dès aujourd'hui.",
    // ADR-964.4 — automatic reminders
    'reminders' => [
        'greeting' => 'Bonjour :name,',
        'due_soon' => [
            'subject' => 'Facture :number : :amount à régler avant le :date',
            'line' => 'Votre facture :number de :amount arrive à échéance le :date. Vous pouvez la régler dès maintenant depuis votre espace Facturation.',
            'action' => 'Voir mes factures',
            'footer' => 'Si vous l\'avez déjà réglée, ignorez ce message.',
        ],
        'identity' => [
            'subject' => 'Complétez votre identité de facturation avant la fin de votre essai',
            'line' => 'Votre essai se termine le :date. Pour que votre première facture soit correcte, complétez l\'adresse et l\'e-mail de facturation de votre entreprise.',
            'action' => 'Compléter mon profil',
        ],
    ],
];
