<?php

// ADR-845 (Leezr 4.2 M8) — export complet des données d'une société.
return [
    'owner_only' => "Seul le propriétaire de l'entreprise peut demander ou télécharger l'export complet des données.",
    'password_invalid' => 'Mot de passe incorrect.',
    'already_running' => 'Un export est déjà en cours de préparation pour cette entreprise.',
    'cooldown' => 'Un export vient d’être demandé : vous pourrez en demander un nouveau dans :minutes minutes.',
    'expired' => 'Ce lien de téléchargement a expiré ou a été révoqué : demandez un nouvel export.',
    'no_scheduled_cancellation' => 'Aucune résiliation programmée à annuler.',
    'exceptional' => [
        'recipient_invalid' => "Le destinataire doit être un membre actif de l'entreprise.",
        'not_awaiting' => "Cette demande n'est plus en attente de validation.",
        'same_operator' => "La demande doit être validée par un autre opérateur que celui qui l'a créée.",
        'disabled' => "L'exécution des exports exceptionnels est désactivée tant que la vérification de l'autorité du représentant n'est pas validée.",
    ],
    'columns' => [
        'last_name' => 'Nom', 'first_name' => 'Prénom', 'email' => 'E-mail', 'membership' => 'Rattachement', 'role' => 'Rôle', 'access' => 'Accès',
        'joined_at' => 'Depuis le', 'employee_number' => 'Matricule', 'phone' => 'Téléphone', 'status' => 'Statut', 'hire_date' => "Date d'entrée",
        'termination_date' => 'Date de sortie', 'department' => 'Service', 'job_role' => 'Poste', 'contract_type' => 'Type de contrat',
        'start_date' => 'Début', 'end_date' => 'Fin', 'weekly_hours' => 'Heures hebdomadaires', 'is_current' => 'En cours', 'reference' => 'Référence',
        'origin_address' => "Adresse d'origine", 'destination_address' => 'Adresse de destination', 'scheduled_at' => 'Prévue le', 'assigned_to' => 'Chauffeur',
        'notes' => 'Notes', 'created_at' => 'Créé le', 'number' => 'Numéro', 'issued_at' => 'Émise le', 'due_at' => 'Échéance', 'paid_at' => 'Payée le',
        'period_start' => 'Début de période', 'period_end' => 'Fin de période', 'subtotal' => 'Montant HT', 'tax_amount' => 'TVA', 'amount' => 'Montant TTC',
        'amount_due' => 'Reste dû', 'currency' => 'Devise', 'plan' => 'Offre', 'interval' => 'Périodicité', 'contracted_price' => 'Prix contracté',
        'cancel_at_period_end' => 'Résiliation programmée', 'date' => 'Date', 'action' => 'Action', 'actor_type' => "Type d'auteur", 'actor_id' => 'Auteur (id)',
        'target_type' => 'Objet', 'target_id' => 'Objet (id)', 'severity' => 'Gravité', 'kind' => 'Nature', 'id' => 'Identifiant', 'file' => 'Fichier dans l’archive',
        // P1b-1 — leave datasets (ADR-966)
        'code' => 'Code', 'name' => 'Libellé', 'category' => 'Catégorie', 'description' => 'Description', 'counting_unit' => 'Unité de décompte', 'accrual_mode' => 'Mode d\'acquisition', 'annual_entitlement' => 'Droit annuel', 'max_balance' => 'Solde maximal', 'carry_over' => 'Report', 'carry_over_deadline_month' => 'Mois limite du report', 'requires_approval' => 'Validation requise', 'is_paid' => 'Rémunéré', 'is_system' => 'Type système', 'enabled' => 'Actif', 'archived_at' => 'Archivé le', 'market_key' => 'Marché', 'template_key' => 'Modèle', 'sort_order' => 'Ordre', 'durations' => 'Durées (JSON)', 'justification_policy' => 'Justificatif', 'justification_delay_hours' => 'Délai du justificatif (heures)', 'min_notice_days' => 'Délai de prévenance (jours)', 'extendable' => 'Prolongeable', 'declarable_by' => 'Déclarable par', 'validated_by' => 'Validé par', 'payroll_effect' => 'Effet sur la paie', 'metadata' => 'Métadonnées (JSON)', 'updated_at' => 'Modifié le', 'entry_id' => 'Écriture', 'leave_type' => 'Type d\'absence', 'entry_type' => 'Type d\'écriture', 'period_key' => 'Période', 'credit' => 'Crédit', 'debit' => 'Débit', 'balance_after' => 'Solde après', 'reference_type' => 'Origine', 'reference_id' => 'Origine (id)', 'correlation_id' => 'Corrélation', 'actor' => 'Auteur', 'recorded_at' => 'Enregistré le', 'accrued' => 'Acquis', 'reserved' => 'Réservé', 'consumed' => 'Pris', 'adjusted' => 'Ajusté', 'available' => 'Disponible', 'reason' => 'Motif', 'employees_credited' => 'Personnes créditées', 'excluded_employees' => 'Personnes exclues (matricules)', 'decided_by' => 'Décidé par', 'decided_at' => 'Décidé le', 'request_id' => 'Demande', 'date_from' => 'Du', 'date_to' => 'Au', 'start_time' => 'Heure de début', 'end_time' => 'Heure de fin', 'days' => 'Jours', 'hours' => 'Heures', 'authorization_status' => 'Autorisation', 'justification_status' => 'Justificatif (statut)', 'justification_due_at' => 'Justificatif attendu le', 'justification_reminded_at' => 'Justificatif relancé le', 'justification_late_at' => 'Justificatif en retard le', 'extends_request_id' => 'Prolonge la demande', 'reviewer' => 'Valideur', 'review_note' => 'Note du valideur', 'reviewed_at' => 'Traitée le', 'consumed_at' => 'Prise le',
        // P1b-2 — billing detail (ADR-966)
        'invoice_number' => 'Facture', 'type' => 'Type', 'module_key' => 'Module', 'quantity' => 'Quantité', 'unit_amount' => 'Prix unitaire', 'billing_snapshot' => 'Coordonnées de facturation (JSON)', 'applied_at' => 'Imputé le', 'provider' => 'Prestataire', 'credit_note_number' => 'Avoir', 'destination' => 'Destination', 'origin' => 'Origine', 'processed_at' => 'Traité le', 'source_type' => 'Source', 'activated_at' => 'Activé le', 'deactivated_at' => 'Désactivé le', 'deactivation_reason' => 'Motif de désactivation', 'method' => 'Moyen', 'label' => 'Libellé du moyen', 'brand' => 'Réseau', 'last4' => '4 derniers chiffres', 'expires' => 'Expiration', 'is_default' => 'Par défaut', 'preferred_debit_day' => 'Jour de prélèvement',
    ],
    'files' => [
        'company' => "Identité, adresse, offre et modules actifs de l'entreprise",
        'members' => 'Utilisateurs rattachés et leur accès', 'employees' => 'Collaborateurs (fiche RH sans rémunération ni identifiant national)',
        'contracts' => 'Contrats de travail (métadonnées ; les documents signés sont dans documents/)', 'shipments' => 'Expéditions et livraisons',
        'invoices' => 'Factures émises par Leezr', 'subscriptions' => 'Historique des abonnements', 'audit' => "Journal d'audit de l'entreprise",
        'documents' => 'Index des documents (inclus, manquants ou hors budget de taille)',
        'time_entries' => 'Pointages', 'time_breaks' => 'Pauses', 'time_daily' => 'Prévu / réalisé (feuilles de temps)', 'time_planning' => 'Planning', 'time_leaves' => 'Absences et congés',
        'leave_types' => 'Types d\'absence et leurs règles', 'leave_ledger' => 'Grand livre des congés (source de tous les soldes)', 'leave_balances' => 'Soldes de congés recalculés depuis le grand livre', 'leave_regularisations' => 'Décisions de régularisation des acquisitions', 'leave_requests' => 'Historique des demandes d\'absence (sans motif ni arrêt : données sensibles en attente de politique)',
        'billing_invoice_lines' => 'Lignes des factures', 'billing_credit_notes' => 'Avoirs', 'billing_payments' => 'Paiements', 'billing_refunds' => 'Remboursements', 'billing_wallet' => 'Mouvements du portefeuille (le solde est le dernier « Solde après »)', 'billing_addons' => 'Options souscrites (add-ons)', 'billing_payment_methods' => 'Moyens de paiement (affichage seulement, jamais de jeton)',
    ],
    'mail' => [
        'partial' => "L'export des données de :company est prêt, mais il est PARTIEL : certaines données n'ont pas pu être incluses. La liste et les motifs sont affichés avant le téléchargement.",
        'subject' => 'Export des données de :company prêt', 'greeting' => 'Bonjour,',
        'ready' => "L'export complet des données de :company est prêt.",
        'expires' => 'Il peut être téléchargé depuis Leezr jusqu’au :date ; il sera ensuite supprimé.',
        'action' => 'Ouvrir la page de téléchargement', 'notYou' => "Si vous n'avez pas demandé cet export, prévenez immédiatement votre administrateur.",
    ],
];
