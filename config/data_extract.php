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
        'core.members:members' => 'historique ADR-846 : membres de l\'entreprise, remis au propriétaire (seul demandeur) — RÉSERVE R1 : un destinataire exceptionnel non propriétaire les reçoit aussi',
        'workforce:employees' => 'historique ADR-846 (format figé) : remis au propriétaire — RÉSERVE R1 : ni permission ni périmètre métier pour un destinataire exceptionnel',
        'workforce:contracts' => 'historique ADR-846 (format figé) : remis au propriétaire — RÉSERVE R1',
        'workforce:time' => 'historique ADR-846 (format figé) : remis au propriétaire — RÉSERVE R1',
        'core.audit:audit' => 'historique ADR-846 : journal de l\'entreprise remis au propriétaire — RÉSERVE R1',
        'core.documents:documents' => 'historique ADR-846 — RÉSERVE BLOQUANTE D2 : tous les documents générés, sans les droits de leur domaine d\'origine (P1c-1)',
        'core.settings:fields_policies' => 'définitions et politiques des champs : réglage de l\'entreprise (settings.manage, sans périmètre dans l\'application)',
        'core.documents:personal_files' => 'P1c-1 (ADR-966.19) : classification des pièces déposées ordinaires — documents.view, le droit de l\'application pour les voir sur toute l\'entreprise (aucun périmètre documentaire n\'existe)',
        'core.documents:protected_personal_files' => 'P1c-1 (ADR-966.19) : certificat médical, casier judiciaire, RIB, numéro de sécurité sociale — sensibles, fermés par la politique d\'exposition (option A)',
        'core.documents:document_details' => 'documents.manage — RÉSERVE R2 : gestion documentaire ≠ consultation de tous les dossiers, à trancher avec P1c-1',
        'workforce_payroll:payroll' => 'écrans de paie à l\'échelle de l\'entreprise pour compensation_read (aucun filtre par salarié, vérifié ADR-966.12)',
        'workforce_payroll:dsn' => 'déclarations de l\'entreprise (payroll_export, sans filtre par salarié dans l\'application)',
        'core.documents:payslip_imports' => 'imports de bulletins de l\'entreprise (payslips.review, sans périmètre dans l\'application)',
        'workforce_discipline:discipline' => 'DisciplineAccess lit toute l\'entreprise ; restriction individuelle « jamais à son propre sujet » (selfScope, ADR-966.13)',
        'workforce_incidents:incidents' => 'DisciplineAccess::canView lit toute l\'entreprise ; restriction individuelle (selfScope, ADR-966.13)',
    ],

    'partial' => [
        // P1b-7a (ADR-966.9) — confidential, closed by default : exported only once the owner's exposure policy opens them
        'workforce_payroll_runs' => 'périodes de paie exportées ; instantanés exported_snapshot / policy_snapshot : pending_policy (contexte complet des règles)',
        'workforce_payroll_lines' => 'lignes de paie exportées ; instantanés compensation / timesheet / export_payload : pending_policy',
        'workforce_payroll_calculations' => 'calculs exportés (montants, détails par clés classées) ; calculation_snapshot : pending_policy',
        'workforce_dsn_declarations' => 'déclarations et fichiers exportés ; payload_snapshot : pending_policy ; messages de validation jamais (peuvent recopier le NIR)',
        'ai_drafts' => 'brouillons de l\'assistant exportés (outil, nature, statut, auteur) ; contenu (payload) : peut porter des données RH — politique du propriétaire',
        'integration_connections' => 'connexions exportées sans credentials ; réglages (settings) projetés clé par clé, aucune clé encore classée : déclarées dans le manifeste',
        'onboarding_uploads' => 'statut des pièces du candidat exporté ; fichiers non validés hors archive (une fois validés, ils deviennent des documents du membre exportés) — P1c / politique',
        'document_versions' => 'métadonnées des versions antérieures exportées (documents/details/versions.csv) ; leurs fichiers ne sont pas dans l\'archive (règle historique : version courante seulement) — P1c, volumes multiples',
        'workforce_presence_incidents' => 'incidents exportés (workforce/time/details/incidents.csv) ; justification libre et document joint : peuvent révéler la santé, P1b-7 (pending_policy)',
        'published_payslips' => 'fichiers du bulletin courant exportés (documents/payslips, historique) ; métadonnées (période, version, révocation, import) : P1b-7 Paie (confidentiel, pending_policy)',
        'field_values' => 'P1b-3 : valeurs des champs ordinaires exportées (fields/values.csv) ; valeurs des champs sensibles, chiffrés ou restreints à des rôles, et valeurs portées par la personne (user) : pending_policy',
        'field_value_changes' => 'P1b-3 : historique des champs ordinaires, jamais une modification masquée, selon la classification ACTUELLE du champ ; le reste : pending_policy',
        'workforce_employee_functions' => 'P1b-3 : fonctions exportées (workforce/organisation/functions.csv) SAUF allowance_cents / currency (pending_policy : rémunération) ; liens avenant / document exportés avec P1b-4 / P1b-5',
        'companies' => 'convention (default_convention_collective_id, convention_*), org_profile_key, week_start_day, address_insee_code — exclues (décision commerciale Platform, pas une donnée de la société) : deferred_payment_allowed, deferred_payment_override, deferred_max_outstanding_cents, financial_freeze, suspension_reason',
        'invoices' => 'P1b-2 : lignes, avoirs, paiements et remboursements exportés à part (billing/*.csv) ; colonnes encore absentes de invoices.csv (format historique figé, ajout en v2 P1c) : taux et motif d\'exonération de TVA, coupon, crédit portefeuille appliqué, facture parente, notes',
        'stored_files' => 'registre des fichiers (ADR-963) : les fichiers des documents et des documents signés sont dans l\'archive (avec leur SHA-256) ; registre lui-même (disque, quota, réservation) et fichiers des justificatifs, discipline, notes de frais, DSN, incidents, imports : P1b-5 / P1b-7',
        'subscriptions' => 'P1b-2 : add-ons exportés (billing/addons.csv) ; colonnes encore absentes de subscriptions.csv (format historique figé, ajout en v2 P1c) : essai, jour d\'ancrage, coupon',
        'users' => 'last_login_at ; jamais password / remember_token',
        'workforce_employees' => 'user_id (lien membre), worker_status, manager_id, metadata, champs personnalisés (field_values)',
        'workforce_employment_contracts' => 'convention, établissement, catégorie / coefficient, forfait (jours/heures), période d\'essai, work_model_key, time_basis ; avenants (workforce_contract_amendments)',
        'workforce_job_roles' => 'P1b-3 : complet (workforce/organisation/job_roles.csv) SAUF default_hourly_rate_cents (pending_policy : élément de rémunération)',
        'workforce_leave_requests' => 'P1b-1 : historique complet exporté (workforce/leave/requests.csv) ; reason, stoppage et metadata dans workforce_leave:absence_files (sensible, fermé par défaut — ADR-966.14)',
        'workforce_shifts' => 'lieu, poste, statut d\'annulation et motif',
    ],

    'not_exported' => [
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
        'company_dashboard_layouts' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Dashboard/CompanyDashboardLayout.php', 'reason' => 'préférence d\'affichage'],
        'company_dashboard_widget_suggestions' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Dashboard/CompanyDashboardWidgetSuggestion.php', 'reason' => 'suggestion calculée'],
        'company_data_exports' => ['status' => 'definitive', 'category' => 'technical', 'owner' => 'Core/DataExport', 'reason' => 'les exports eux-mêmes'],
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
