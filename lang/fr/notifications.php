<?php

return [
    'workforce_planning_published' => [
        'title' => 'Planning publié',
        'body' => 'Votre planning (:period) est disponible — :count créneau(x).',
    ],
    'workforce_shift_swap_request' => [
        'title' => 'Demande d\'échange de créneau',
        'body' => ':name vous propose son créneau du :day.',
    ],
    'workforce_shift_swap_to_approve' => [
        'title' => 'Échange de créneau à valider',
        'body' => ':name et :with sont d\'accord pour le créneau du :day.',
    ],
    'workforce_request_decided' => [
        'title' => 'Votre demande : :outcome',
        'body' => ':what — :outcome.:reason',
    ],
    'workforce_shift_swap_decided' => [
        'title' => 'Échange de créneau : :outcome',
        'body' => 'Créneau du :day — :outcome.',
    ],
    'workforce_announcement' => [
        'title' => 'Nouvelle annonce',
        'body' => ':title',
    ],
    'workforce_request_reminded' => [
        'title' => 'Demande en attente depuis 48 h',
        'body' => 'Une demande attend votre décision.',
    ],
    'workforce_request_escalated' => [
        'title' => 'Demande transmise (sans réponse depuis 96 h)',
        'body' => 'Une demande sans réponse vous est transmise.',
    ],
    'workforce_planning_changed' => [
        'title' => 'Planning modifié',
        'body' => 'Votre planning (:period) a été modifié.',
    ],
    'billing_payment_failed' => [
        'title' => 'Paiement échoué',
        'body' => 'Une tentative de paiement pour la facture #:invoice_id a échoué.',
    ],
    'billing_invoice_created' => [
        'title' => 'Nouvelle facture',
        'body' => 'La facture #:invoice_id de :amount a été créée.',
    ],
    'billing_payment_received' => [
        'title' => 'Paiement effectué',
        'body' => 'Votre facture de :amount est acquittée.',
    ],
    // ADR-781 — Platform side : money collected from a customer company.
    'platform_payment_collected' => [
        'title' => 'Paiement encaissé',
        'body' => ':company_name a réglé :amount (facture :invoice_number).',
    ],
    'billing_plan_changed' => [
        'title' => 'Plan modifié',
        'body' => 'Votre plan a été changé pour :plan_name.',
    ],
    'billing_plan_change_payment_required' => [ // ADR-964.1 (D)
        'title' => "Changement d'offre : action requise",
        'body' => "Votre demande de passage à :plan_name nécessite votre attention : voir la page Facturation.",
    ],
    'billing_price_change_scheduled' => [ // ADR-962.88
        'title' => "Évolution de votre tarif",
        'body' => "Votre tarif :plan_name passe de :current_price à :new_price à partir du :date.",
    ],
    'billing_invoice_due_soon' => [ // ADR-964.4
        'title' => 'Facture à régler bientôt',
        'body' => 'Votre facture :number de :amount arrive à échéance le :date.',
    ],
    'billing_identity_incomplete' => [ // ADR-964.4
        'title' => 'Identité de facturation à compléter',
        'body' => "Complétez l'adresse et l'e-mail de facturation avant la fin de votre essai, le :date.",
    ],
    'billing_trial_expiring' => [
        'title' => 'Essai expirant',
        'body' => 'Votre essai expire dans :days jours.',
    ],
    'billing_trial_started' => [
        'title' => 'Essai démarré',
        'body' => 'Votre essai a commencé. Bienvenue !',
    ],
    'billing_trial_converted' => [
        'title' => 'Essai converti',
        'body' => 'Votre essai a été converti en abonnement actif.',
    ],
    'billing_payment_method_expiring' => [
        'title' => 'Moyen de paiement expirant',
        'body' => 'Votre moyen de paiement se terminant par :last4 expire bientôt.',
    ],
    'billing_contract_ending' => [
        'title' => 'Fin de contrat le :date',
        'body' => 'Votre contrat prend fin le :date (dans :days jour(s)). Vous pouvez encore annuler la résiliation.',
    ],
    'billing_contract_ended' => [
        'title' => 'Contrat terminé',
        'body' => 'Votre contrat est terminé. Récupérez vos données avant le :date : une extraction finale vous est proposée.',
    ],
    'billing_recovery_ending' => [
        'title' => 'Récupération de vos données',
        'body' => "Plus que :days jour(s) pour récupérer vos données (jusqu'au :date).",
    ],
    'billing_account_suspended' => [
        'title' => 'Compte suspendu',
        'body' => 'Votre compte a été suspendu en raison de factures impayées.',
    ],
    'billing_addon_activated' => [
        'title' => 'Module activé',
        'body' => 'Le module :module_name a été activé.',
    ],
    'members_invited' => [
        'title' => 'Membre invité',
        'body' => ':member_name a été invité à rejoindre l\'équipe.',
    ],
    'members_joined' => [
        'title' => 'Membre rejoint',
        'body' => ':member_name a rejoint l\'équipe.',
    ],
    'members_removed' => [
        'title' => 'Membre retiré',
        'body' => ':member_name a été retiré de l\'équipe.',
    ],
    'members_role_changed' => [
        'title' => 'Rôle modifié',
        'body' => 'Le rôle de :member_name a été changé pour :role_name.',
    ],
    'modules_activated' => [
        'title' => 'Module activé',
        'body' => 'Le module :module_name a été activé.',
    ],
    'modules_deactivated' => [
        'title' => 'Module désactivé',
        'body' => 'Le module :module_name a été désactivé.',
    ],
    'documents_expiring_soon' => [
        'title' => 'Document bientôt expiré',
        'body' => 'Le document :document_type de :member_name expire le :expires_at.',
    ],
    'documents_expired' => [
        'title' => 'Document expiré',
        'body' => 'Le document :document_type de :member_name a expiré le :expires_at.',
    ],
    'documents_submitted' => [
        'title' => 'Document soumis',
        'body' => ':member_name a soumis le document :document_type pour vérification.',
    ],
    'documents_request_new' => [
        'title' => 'Document demandé',
        'body' => 'Un document :document_type vous a été demandé.',
    ],
    'documents_reviewed' => [
        'title' => 'Document vérifié',
        'body' => 'Votre document :document_type a été :status.',
    ],

    'security_alert' => [
        'title' => 'Alerte de sécurité',
        'body' => 'Un événement de sécurité a été détecté.',
    ],

    // Platform-scoped topics
    'platform_new_subscription' => [
        'title' => 'Nouvel abonnement',
        'body' => 'L\'entreprise :company_name a souscrit au plan :plan_name.',
    ],
    'platform_plan_changed' => [
        'title' => 'Changement de plan',
        'body' => 'L\'entreprise :company_name est passée du plan :old_plan au plan :new_plan.',
    ],
    'platform_cancellation_requested' => [
        'title' => 'Demande de résiliation',
        'body' => 'L\'entreprise :company_name a demandé la résiliation de son abonnement.',
    ],
    'platform_payment_failed_alert' => [
        'title' => 'Échec de paiement',
        'body' => 'Le paiement de l\'entreprise :company_name a échoué (facture #:invoice_id).',
    ],
    'platform_new_company_registered' => [
        'title' => 'Nouvelle entreprise inscrite',
        'body' => 'L\'entreprise :company_name vient de s\'inscrire sur la plateforme.',
    ],
    'platform_trial_expired' => [
        'title' => 'Essai expiré',
        'body' => 'L\'essai de l\'entreprise :company_name a expiré sans conversion.',
    ],
    'platform_account_suspended' => [
        'title' => 'Compte suspendu',
        'body' => 'Le compte de l\'entreprise :company_name a été suspendu.',
    ],

    // Support topics
    'support_ticket_created' => [
        'title' => 'Nouveau ticket support',
        'body' => ':company_name a ouvert un ticket : :subject',
    ],
    'support_ticket_replied' => [
        'title' => 'Réponse sur votre ticket',
        'body' => 'Nouvelle réponse sur le ticket « :subject ».',
    ],
    'support_ticket_resolved' => [
        'title' => 'Ticket résolu',
        'body' => 'Votre ticket « :subject » a été résolu.',
    ],
    'support_ticket_assigned' => [
        'title' => 'Ticket assigné',
        'body' => 'Le ticket « :subject » vous a été assigné.',
    ],
    // ADR-896 — was missing (label fallback, English for everyone)
    'workforce_referral_received' => [
        'title' => 'Candidature reçue par parrainage',
        'body' => 'Une candidature a été déposée pour le poste « :position ». Elle attend votre examen.',
    ],
    'workforce_absence_justification_expected' => [
        'title' => 'Justificatif attendu',
        'body' => 'Un justificatif est attendu pour votre absence du :date (avant le :due). Déposez-le depuis Mon activité › Mes absences.',
    ],
    'workforce_absence_justification_reminder' => [
        'title' => 'Rappel : justificatif attendu',
        'body' => 'Le justificatif de votre absence du :date est attendu avant le :due.',
    ],
    'workforce_absence_justification_late' => [
        'title' => 'Justificatif en retard : :name',
        'body' => 'Le justificatif de l\'absence du :date n\'a pas été reçu avant le :due. Rien n\'est décidé automatiquement.',
    ],
    'workforce_absence_justification_received' => [
        'title' => 'Justificatif reçu : :name',
        'body' => 'Un justificatif a été déposé pour l\'absence du :date : examen attendu.',
    ],
    'workforce_leave_accrual_to_regularise' => [
        'title' => 'Acquisition des congés à régulariser',
        'body' => 'L\'acquisition des congés n\'a pas été enregistrée depuis :from (module interrompu). Les droits des salariés ne sont pas perdus : vérifiez puis régularisez ces mois. Rien n\'est crédité automatiquement.',
    ],
    'workforce_absence_justification_decided' => [
        'title' => 'Justificatif examiné',
        'body' => 'Votre justificatif pour l\'absence du :date a été examiné. Consultez Mes absences.',
    ],
    'workforce_presence_reminder' => [
        'title' => 'Vous étiez attendu(e) à :start',
        'body' => 'Aucun pointage pour votre créneau du :date (:start). Pointez maintenant ou signalez un oubli / une absence.',
    ],
    'workforce_presence_incident' => [
        'title' => ':name : :what',
        'body' => ':what — créneau du :date à :start. À traiter dans Demandes & validations.',
    ],
    'workforce_presence_escalated' => [
        'title' => 'Incident non traité : :name',
        'body' => ':what du :date (:start) sans action depuis le délai d\'escalade.',
    ],
    'workforce_presence_justified' => [
        'title' => 'Justification reçue : :name',
        'body' => ':what du :date — une décision est attendue.',
    ],
    // ADR-910 R3 — an absence recorded for the employee (neutral : never the nature)
    'workforce_work_incident_declared' => [
        'title' => 'Incident professionnel vous concernant',
        'body' => 'Un incident du :date a été déclaré. Vous pouvez envoyer vos observations depuis Mon espace.',
    ],
    'workforce_work_incident_qualified' => [
        'title' => 'Incident professionnel examiné',
        'body' => "L'incident du :date a été examiné. Consultez la décision dans Mon espace.",
    ],
    'workforce_work_incident_to_review' => [
        'title' => 'Incident à examiner : :name',
        'body' => 'Un incident du :date a été déclaré et attend son examen.',
    ],
    'workforce_work_incident_observation' => [
        'title' => 'Observations reçues : :name',
        'body' => "Des observations ont été envoyées sur l'incident du :date.",
    ],
    'workforce_absence_recorded' => [
        'title' => 'Absence enregistrée',
        'body' => 'Une absence a été enregistrée pour vous du :from au :to. Le détail est dans Mon activité › Mes absences.',
    ],
    'workforce_discipline_convocation' => [
        'title' => "Convocation à un entretien préalable",
        'body' => "Une convocation a été enregistrée pour vous. Le détail est dans Mon espace › Aujourd'hui.",
    ],
    'workforce_discipline_sanction_notified' => [
        'title' => "Sanction notifiée",
        'body' => "Une sanction disciplinaire vous a été notifiée. Le courrier est dans Mon espace › Aujourd'hui.",
    ],
    'workforce_discipline_sanction_cancelled' => [
        'title' => "Sanction annulée",
        'body' => "Une sanction disciplinaire qui vous avait été notifiée a été annulée. Le détail est dans Mon espace › Aujourd'hui.",
    ],
    'workforce_discipline_case_auto_opened' => [
        'title' => "Dossier disciplinaire à examiner",
        'body' => "Des faits répétés ont ouvert un dossier préparatoire. Rien n'est décidé : il est à examiner dans Discipline › Dossiers.",
    ],
    'modules_lifecycle_failed' => [
        'title' => 'Changement programmé non appliqué',
        'body' => 'L\'action programmée sur « :module » (:action, le :date) n\'a pas eu lieu : :reason Rien n\'a été modifié ni facturé.',
    ],
];
