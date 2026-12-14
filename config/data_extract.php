<?php

/*
 * ADR-966 / P1b — governance of the Company data archive coverage (Data Extract Engine).
 * Every structure attached to a company (company_id, FK chain, or listed in tenant_outside_fk) must be EITHER covered by a
 * DatasetDefinition::tables of a provider OR listed in not_exported — enforced by DataExtractCoverageInvariantTest (no
 * frozen count : a new migration that is not classified fails the suite). Statuses :
 *  - definitive     : never in the archive (secret, technical, platform_internal) — reason required ;
 *  - backlog        : legitimately the company's, NOT YET exported (P1b) — provisional, never a silent permanent exclusion ;
 *  - pending_policy : sensitive / confidential, provider allowed but inclusion awaits the owner's policy decision.
 * partial : covered tables whose business columns are not all exported yet (documented gap).
 * Seeded from the P1-0 inventory (docs/bmad/p1-0-inventaire-donnees-tenant.md).
 */

return [
    // ADR-974.6 (P1c-5.7) — the engine's private temporary root (never sys_get_temp_dir) : stable, private (0700), outside the
    // public and release directories, the same for CLI, FPM and workers ; counted by the disk capacity checks
    'temp_root' => env('DATA_EXTRACT_TEMP_ROOT', storage_path('app/data-extract-tmp')),

    'tenant_outside_fk' => [
        'companies' => 'racine du tenant',
        'users' => 'personne membre, via memberships.user_id',
        'email_attachments' => 'email_log_id→email_logs (sans FK)',
        'notification_preferences' => 'user_id (préférence du membre)',
        'two_factor_credentials' => 'authenticatable (membre)',
        'personal_access_tokens' => 'tokenable (membre)',
        'sessions' => 'user_id',
        'password_reset_tokens' => 'email du membre',
    ],

    'references' => [
        'company_permissions' => 'référentiel des permissions (interpréter les rôles)',
        'company_role_permission' => 'pivot rôle ↔ permission',
        'convention_collectives' => 'référentiel des conventions (IDCC, libellé)',
        'jobdomains' => 'référentiel métier (clé)',
        'legal_statuses' => 'référentiel des statuts juridiques',
        'markets' => 'référentiel Market (clé)',
        'notification_topics' => 'référentiel des sujets',
        'plans' => 'catalogue des plans',
    ],

    /*
     * P1b-7 (ADR-966.8) — the owner's exposure policy : the ONLY way a confidential or sensitive dataset enters an archive.
     * One entry per dataset key, with the decision that opened it. Empty = every such dataset locked. Never read from a request.
     */
    'exposure' => [
        // historical : in the archive since ADR-846 (before P1b), kept as is pending the owner's policy — flagged, not new
        'core.documents:documents' => ['decision' => 'historical — archive content since ADR-846, to be confirmed by the owner\'s policy'],
    ],

    /*
     * ADR-966.16 (P1c-2) — every dataset declares its scope (DatasetDefinition::$scope). A « company » dataset carrying
     * personal, confidential or sensitive data is justified here : why the WHOLE company is legitimate for its holder.
     * « RÉSERVE » marks a known security reserve, tracked in docs/bmad/data-extract-p1b-consolidated.md.
     */
    'company_scope' => [
        'core.members:members' => 'membres de l\'entreprise : members.view&members.manage (ADR-982 O1 — RÉSERVE R1 levée : un destinataire exceptionnel doit les détenir)',
        'workforce:time' => 'historique ADR-846 (format figé) : remis au propriétaire — RÉSERVE R1 maintenue : temps, planning et absences mêlés (un type d\'absence peut révéler la santé) ; aucune permission unique ne l\'ouvre sans surexposer (ADR-982 O1) : réservé au propriétaire pour un membre',
        'core.audit:audit' => 'journal de l\'entreprise : audit.view, l\'écran du journal (ADR-982 O1 — RÉSERVE R1 levée)',
        'core.documents:documents' => 'historique ADR-846 — RÉSERVE BLOQUANTE D2 : tous les documents générés, sans les droits de leur domaine d\'origine (P1c-1)',
        'core.settings:fields_policies' => 'définitions et politiques des champs : réglage de l\'entreprise (settings.manage, sans périmètre dans l\'application)',
        'core.documents:personal_files' => 'P1c-1 (ADR-966.19) : classification des pièces déposées ordinaires — documents.view, le droit de l\'application pour les voir sur toute l\'entreprise (aucun périmètre documentaire n\'existe)',
        'core.documents:identity_files' => 'ADR-982 (O1) : pièces d\'identité — documents.view_confidential | workforce.sensitive_read | documents.manage, la règle de l\'application pour celles d\'autrui (aucun périmètre documentaire n\'existe)',
        'core.documents:protected_personal_files' => 'P1c-1 (ADR-966.19) : certificat médical, casier judiciaire, RIB, numéro de sécurité sociale — sensibles, fermés par la politique d\'exposition (option A)',
        'core.documents:document_details' => 'documents.manage — RÉSERVE R2 : gestion documentaire ≠ consultation de tous les dossiers, à trancher avec P1c-1',
        'workforce_payroll:payroll' => 'écrans de paie à l\'échelle de l\'entreprise pour compensation_read (aucun filtre par salarié, vérifié ADR-966.12)',
        'workforce_payroll:dsn' => 'déclarations de l\'entreprise (payroll_export, sans filtre par salarié dans l\'application)',
        'workforce_payroll:dsn_returns' => 'réponses de l\'organisme et décisions sur les déclarations de l\'entreprise (payroll_export, comme les déclarations)', // M-D.2
        'workforce_payroll:calculation_snapshots' => 'P1c-6 : calculs de paie de l\'entreprise (écrans payroll_prepare + compensation_read, sans filtre par salarié)',
        'workforce_payroll:dsn_snapshots' => 'P1c-6 : contenu déclaré de l\'entreprise, sans identité (payroll_export + compensation_read, sans filtre par salarié)',
        'core.documents:payslip_imports' => 'imports de bulletins de l\'entreprise (payslips.review, sans périmètre dans l\'application)',
        'workforce_discipline:discipline' => 'DisciplineAccess lit toute l\'entreprise ; restriction individuelle « jamais à son propre sujet » (selfScope, ADR-966.13)',
        'core.settings:classified_field_values' => 'P1c-4 (ADR-966.30) : valeurs des champs classés — members.sensitive_read, le droit de l\'application pour les lire en clair sur toute l\'entreprise (FieldResolverService, aucun périmètre) ; sensibles, fermées par la politique d\'exposition',
        'workforce_incidents:incidents' => 'DisciplineAccess::canView lit toute l\'entreprise ; restriction individuelle (selfScope, ADR-966.13)',
    ],

    /*
     * P1c-4 (ADR-966.30) — a structure is partial only while one of its columns has no decision : that is now MEASURED on the
     * real schema (CoverageInventory : undeclared, or a provisional « pending_policy » exclusion), never listed by hand. The
     * invariant requires none (DataExtractCoverageInvariantTest). Kept empty for a row-level gap a column cannot express.
     */
    'partial' => [],

    'not_exported' => [
        // P1c-4 (ADR-966.30) — referenced only by a member's notifications (individual) and his preferences : no company data names a topic
        'notification_topics' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Notifications', 'reason' => 'référentiel des sujets, cité seulement par les notifications (individuelles) et les préférences du membre'],
        'ai_request_logs' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'assistant (IA)', 'reason' => 'journal technique IA'],
        'ai_tool_calls' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'assistant (IA)', 'reason' => 'journal technique IA'],
        'api_idempotency_keys' => ['status' => 'definitive', 'category' => 'secret', 'owner' => 'Core/Integrations', 'reason' => 'clé technique d\'API'],
        'api_request_logs' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Integrations', 'reason' => 'journal technique d\'API'],
        'api_tokens' => ['status' => 'definitive', 'category' => 'secret', 'owner' => 'Core/Integrations', 'reason' => 'jeton d\'API (hash)'],
        'billable_events' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'événements facturables internes'],
        'billing_checkout_sessions' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'session de paiement'],
        'billing_coupon_usages' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'usage de coupon commercial'],
        'billing_covered_intervals' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'dérivé de facturation'],
        'billing_expected_confirmations' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Billing', 'reason' => 'attente de confirmation de paiement'],
        'billing_invoice_line_analytics' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'analytique Platform'],
        'billing_runs' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Billing', 'reason' => 'exécutions'],
        'billing_spend_intents' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'intention de paiement'],
        'billing_watermarks' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'curseur de facturation'],
        'billing_disputes' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'ADR-971 — litige de paiement (prestataire), supervision et comptabilité Platform'],
        'billing_dispute_movements' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'ADR-971 — mouvements de fonds réels d\'un litige (prestataire)'],
        'billing_dispute_events' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Billing', 'reason' => 'ADR-971 — historique des événements de litige reçus'],
        'subscription_lifecycle_events' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'ADR-968.2 — journal de mesure Platform (churn, conversion) ; l\'abonnement et ses factures sont exportés par billing'],
        'company_dashboard_layouts' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Dashboard/CompanyDashboardLayout.php', 'reason' => 'préférence d\'affichage'],
        'company_dashboard_widget_suggestions' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Dashboard/CompanyDashboardWidgetSuggestion.php', 'reason' => 'suggestion calculée'],
        'company_data_exports' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/DataExport', 'reason' => 'les exports eux-mêmes'],
        'company_data_export_volumes' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/DataExport', 'reason' => 'les fichiers publiés des exports eux-mêmes (volumes, index)'],
        'company_data_export_download_tickets' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/DataExport', 'reason' => 'tickets de téléchargement à usage unique (60 s) : seule leur empreinte est conservée, aucune donnée de l\'entreprise (ADR-974.8)'],
        'company_data_export_streams' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/DataExport', 'reason' => 'créneaux de téléchargement en cours (limite de concurrence, heartbeat) : état technique éphémère (ADR-974.8)'],
        'data_extract_cleanup_issues' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/DataExport', 'reason' => 'suivi technique du nettoyage des fichiers d\'extraction (échecs, anomalies), sans donnée métier'],
        'company_event_sequences' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core', 'reason' => 'séquence technique'],
        'company_module_activation_reasons' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Modules', 'reason' => 'raisons d\'activation'],
        'company_module_setups' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Modules', 'reason' => 'état d\'installation'],
        'company_modules' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Modules', 'reason' => 'cache d\'activation (ModuleGate fait foi)'],
        'company_payment_customers' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Billing', 'reason' => 'P1b-2 : identifiant client chez le prestataire de paiement et copie technique de l\'identité (déjà dans company.json) — aucune donnée propre à l\'entreprise'],
        'company_preset_snapshots' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Jobdomains', 'reason' => 'instantané technique'],
        'company_sequences' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core', 'reason' => 'compteur de numérotation'],
        'company_storage_usage' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Storage', 'reason' => 'compteur de stockage'],
        'domain_events' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Live', 'reason' => 'outbox d\'événements'],
        'email_attachments' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Email', 'reason' => 'pièces des e-mails envoyés'],
        'email_logs' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Email', 'reason' => 'journal d\'envoi (contenu = notifications)'],
        'email_threads' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Platform/Email', 'reason' => 'boîte de réception de l\'opérateur Platform (ADR-848) : correspondance de l\'opérateur, company_id = classement interne ; l\'entreprise détient ses propres copies'],
        'event_consumptions' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core', 'reason' => 'consommation d\'événements'],
        'financial_ledger_entries' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'comptabilité Platform'],
        'financial_periods' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'comptabilité Platform'],
        'financial_snapshots' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'agrégat Platform'],
        'integration_inbound_events' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Integrations', 'reason' => 'file entrante'],
        'integration_sync_conflicts' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Integrations', 'reason' => 'conflits de synchronisation (résolus dans les données)'],
        'integration_sync_items' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Integrations', 'reason' => 'file de synchronisation'],
        'integration_sync_runs' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Integrations', 'reason' => 'exécutions de synchronisation'],
        'jobdomain_company_fields' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Fields', 'reason' => 'P1b-3 : configuration Platform du métier (champs proposés par jobdomain, mise à jour par un opérateur Platform) — pas une donnée de l\'entreprise ; les champs qu\'elle utilise sont dans fields/definitions.csv'],
        'module_automation_states' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core', 'reason' => 'état de reprise P0'],
        'module_contributions' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Modules', 'reason' => 'catalogue des contributions déclarées par les modules (Platform) ; les décisions de l\'entreprise sont exportées (settings/modules/contribution_decisions.csv)'],
        'notification_events' => ['status' => 'individual', 'category' => 'personal', 'owner' => 'Core/Notifications', 'reason' => 'messagerie individuelle (une ligne par destinataire) : jamais dans l\'archive administrative de l\'entreprise ; relève d\'une extraction individuelle future (procédure distincte à cadrer, sans divulgation de tiers) — les événements métier collectifs restent livrés par leurs fournisseurs (ADR-966.15)'],
        'notification_preferences' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Notifications', 'reason' => 'préférence du membre'],
        'onboarding_sessions' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Workforce/Onboarding', 'reason' => 'session d\'accueil'],
        'organization_preset_applications' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Workforce/Organization', 'reason' => 'trace d\'application de preset'],
        'password_reset_tokens' => ['status' => 'definitive', 'category' => 'secret', 'owner' => 'Core', 'reason' => 'jeton de réinitialisation'],
        'payslip_quota_usage' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Documents', 'reason' => 'quota commercial'],
        'personal_access_tokens' => ['status' => 'definitive', 'category' => 'secret', 'owner' => 'Core', 'reason' => 'jeton'],
        'plan_change_intents' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'intention commerciale'],
        'company_contract_closures' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Billing', 'reason' => 'P4 : fin de contrat (échéance de récupération, rappels envoyés) — trace contractuelle de la Platform, pas une donnée de l\'entreprise ; l\'abonnement et ses factures restent exportés'],
        'module_lifecycle_intents' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Modules', 'reason' => 'P3 : programmation d\'activation / désactivation (état transitoire ; la décision reste dans l\'audit de l\'entreprise)'],
        'platform_alerts' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Alerts', 'reason' => 'alerte Platform'],
        'platform_company_creations' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Platform/Companies', 'reason' => 'trace de création Platform'],
        'preset_applications' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Presets', 'reason' => 'trace d\'application de preset'],
        'registration_funnel_events' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Registration', 'reason' => 'mesure d\'inscription'],
        'scheduled_debits' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Billing', 'reason' => 'échéancier de prélèvement technique'],
        'security_alerts' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Security', 'reason' => 'alerte sécurité interne'],
        'sessions' => ['status' => 'definitive', 'category' => 'secret', 'owner' => 'Core', 'reason' => 'session'],
        'two_factor_credentials' => ['status' => 'definitive', 'category' => 'secret', 'owner' => 'Core/Auth', 'reason' => 'secret 2FA'],
        'usage_snapshots' => ['status' => 'definitive', 'category' => 'platform_internal', 'owner' => 'Core/Usage', 'reason' => 'agrégat d\'usage'],
        'webhook_deliveries' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Integrations', 'reason' => 'journal de livraison'],
        'workflow_execution_logs' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/Automation', 'reason' => 'journal d\'exécution des règles'],
        'workforce_dsn_submission_locks' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'workforce · Paie', 'reason' => 'verrou'],
        'workforce_favorites' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'workforce', 'reason' => 'préférence d\'affichage'],
        'workforce_onboardings' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'workforce', 'reason' => 'état de l\'assistant de mise en route de l\'entreprise (étapes faites / reportées) ; ce qu\'il a configuré est exporté avec la configuration'],
        'workforce_planning_notification_outbox' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'workforce · Planning', 'reason' => 'outbox'],
        'workforce_planning_operations' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'workforce_planning', 'reason' => 'pile annuler/rétablir de l\'éditeur de planning (état technique) ; le planning résultant est exporté (workforce/time/planning_*, workforce/planning/*)'],
        'workforce_presence_detection_states' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'workforce · Présence', 'reason' => 'état de détection'],
        'workforce_request_escalations' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'workforce', 'reason' => 'journal de routage des relances (destinataires notifiés, étape) ; les demandes et leur décision sont exportées'],
    ],
];
