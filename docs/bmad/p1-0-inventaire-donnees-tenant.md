# P1-0 — Inventaire de couverture des données tenant (lecture seule)

> 2026-12-12. Schéma local (`leezr`, migrations à jour). **Aucun code.** Classement **proposé**, à revoir avec ChatGPT avant P1a/P1b. Script de mesure reproductible (information_schema : colonnes `company_id`, clés étrangères en chaîne vers une table tenant).

## 1. Mesure

- 276 tables au total ; **175 portent `company_id`**, **14 y sont rattachées indirectement** (clé étrangère).
- 199 colonnes JSON dans le périmètre tenant (paramètres, métadonnées, champs personnalisés) : leur contenu doit être exporté avec la ligne qui les porte, jamais à part.
- 0 table tenant avec suppression logique (`deleted_at`) : aucune donnée « supprimée mais conservée » à arbitrer.
- Hors mesure mais exportés : `companies` (company.json) et `users` via `memberships` (members.csv) — tables sans `company_id`, rattachées par l'appartenance.
- Aucune table du chantier Device Manager / Live Cockpit (Claude Code 2) n'est dans ce schéma : leur classement sera fait avec eux, avant P1b.
- **Limite** : les rattachements **polymorphes** (`*_type` / `*_id`, ex. `stored_files`, `field_values`) n'ont pas de clé étrangère ; ils sont classés à la main ci-dessous et devront être vérifiés par les relations `morphTo` des modèles (P1b).

## 2. Synthèse

| Catégorie | Tables |
|---|---|
| **Omission métier** | 104 |
| Technique | 32 |
| Exporté | 16 |
| Interne Platform / commercial | 15 |
| Dérivé / recalculable | 12 |
| Exclu — secret | 7 |
| Exporté partiellement | 3 |

**Écart réel** : l'export actuel couvre 16 tables (et 3 partiellement) ; **104 tables de données métier ne sont pas exportées** (actes, discipline, grand livre et types de congés, paie, signatures, présence, absences et justificatifs, sorties, notes de frais, champs personnalisés, rôles, paiements, avoirs, portefeuille…).

## 3. Classement table par table

| Table | Catégorie | Motif / destination | Rattachement |
|---|---|---|---|
| `ai_assistant_settings` | **Omission métier** | core | company_id |
| `ai_drafts` | **Omission métier** | core | company_id |
| `ai_request_logs` | Technique | journal technique IA | company_id |
| `ai_standing_orders` | **Omission métier** | core | company_id |
| `ai_tool_calls` | Technique | journal technique IA | company_id |
| `api_clients` | Exclu — secret | secrets d'API (identité exportable sans secret) | company_id |
| `api_idempotency_keys` | Technique | idempotence | indirect: via api_client_id→api_clients |
| `api_request_logs` | Technique | journal technique | company_id |
| `api_tokens` | Exclu — secret | jetons | indirect: via api_client_id→api_clients |
| `billable_events` | Interne Platform / commercial | facturation interne | company_id |
| `billing_checkout_sessions` | Interne Platform / commercial | session de paiement | company_id |
| `billing_coupon_usages` | Interne Platform / commercial | commercial interne | company_id |
| `billing_covered_intervals` | Dérivé / recalculable | dérivé facturation | company_id |
| `billing_expected_confirmations` | Technique | attente de confirmation | company_id |
| `billing_invoice_line_analytics` | Dérivé / recalculable | agrégat | company_id |
| `billing_runs` | Technique | exécutions | company_id |
| `billing_spend_intents` | Interne Platform / commercial | intention de paiement interne | company_id |
| `billing_watermarks` | Dérivé / recalculable | curseur | company_id |
| `company_addon_subscriptions` | **Omission métier** | billing | company_id |
| `company_audit_logs` | Exporté | audit/company_audit_log.csv | company_id |
| `company_convention_evidence` | **Omission métier** | core | company_id |
| `company_dashboard_layouts` | Technique | préférence d'affichage | company_id |
| `company_dashboard_widget_suggestions` | Dérivé / recalculable | suggestions calculées | company_id |
| `company_data_exports` | Technique | les exports eux-mêmes | company_id |
| `company_document_settings` | **Omission métier** | documents | company_id |
| `company_documents` | Exporté | documents/company | company_id |
| `company_event_sequences` | Dérivé / recalculable | compteur | company_id |
| `company_jobdomain` | **Omission métier** | core | company_id |
| `company_module_activation_reasons` | Technique | raisons d'activation (état, pas une donnée métier) | company_id |
| `company_module_field_mappings` | **Omission métier** | core | company_id |
| `company_module_setups` | Technique | état d'installation | company_id |
| `company_modules` | Technique | cache d'activation (ModuleGate fait foi) | company_id |
| `company_payment_customers` | Exclu — secret | identifiants prestataire de paiement | company_id |
| `company_payment_profiles` | Exclu — secret | moyens de paiement (jetons prestataire) | company_id |
| `company_payroll_rule_overrides` | **Omission métier** | core | company_id |
| `company_policies` | **Omission métier** | core | company_id |
| `company_preset_snapshots` | Technique | instantané technique | company_id |
| `company_role_permission` | **Omission métier** | core | indirect: via company_role_id→company_roles |
| `company_roles` | **Omission métier** | core | company_id |
| `company_sequences` | Dérivé / recalculable | compteur de numérotation | company_id |
| `company_storage_usage` | Dérivé / recalculable | compteur | company_id |
| `company_wallet_transactions` | **Omission métier** | billing | indirect: via wallet_id→company_wallets |
| `company_wallets` | **Omission métier** | billing | company_id |
| `convention_change_impacts` | **Omission métier** | core | company_id |
| `credit_notes` | **Omission métier** | billing | company_id |
| `document_campaign_recipients` | **Omission métier** | documents | company_id |
| `document_campaigns` | **Omission métier** | documents | company_id |
| `document_request_events` | **Omission métier** | documents | company_id |
| `document_requests` | **Omission métier** | documents | company_id |
| `document_templates` | **Omission métier** | documents | company_id |
| `document_type_activations` | **Omission métier** | documents | company_id |
| `document_types` | **Omission métier** | documents | company_id |
| `document_versions` | **Omission métier** | documents | company_id |
| `domain_events` | Technique | outbox d'événements | company_id |
| `email_logs` | Technique | journal d'envoi | company_id |
| `email_threads` | **Omission métier** | core | company_id |
| `event_consumptions` | Technique | consommation d'événements | indirect: via domain_event_id→domain_events |
| `field_activations` | **Omission métier** | core | company_id |
| `field_definitions` | **Omission métier** | core | company_id |
| `field_value_changes` | **Omission métier** | core | company_id |
| `field_values` | **Omission métier** | core | indirect: via field_definition_id→field_definitions |
| `financial_ledger_entries` | Interne Platform / commercial | comptabilité Platform | company_id |
| `financial_periods` | Interne Platform / commercial | comptabilité Platform | company_id |
| `financial_snapshots` | Dérivé / recalculable | agrégat | company_id |
| `generated_documents` | Exporté | documents/generated | company_id |
| `integration_connections` | Exclu — secret | identifiants de connexion tiers | company_id |
| `integration_external_ids` | Technique | correspondance d'identifiants (utile à une migration : à trancher) | company_id |
| `integration_inbound_events` | Technique | file entrante | company_id |
| `integration_sync_conflicts` | Technique | conflits techniques | company_id |
| `integration_sync_items` | Technique | file de synchronisation | indirect: via integration_sync_run_id→integration_sync_runs |
| `integration_sync_runs` | Technique | exécutions | company_id |
| `invoice_lines` | **Omission métier** | billing | indirect: via invoice_id→invoices |
| `invoices` | Exporté | billing | company_id |
| `jobdomain_company_fields` | Interne Platform / commercial | catalogue | indirect: via field_definition_id→field_definitions |
| `leave_accrual_regularisations` | **Omission métier** | core | company_id |
| `member_documents` | Exporté | documents/personnel | company_id |
| `memberships` | Exporté | members.csv | company_id |
| `module_automation_states` | Technique | état P0 | company_id |
| `module_contribution_decisions` | **Omission métier** | core | company_id |
| `module_contributions` | Interne Platform / commercial | catalogue | indirect: via document_type_id→document_types |
| `notification_events` | Technique | notifications envoyées (à trancher : historique utile ?) | company_id |
| `onboarding_invitations` | **Omission métier** | core | company_id |
| `onboarding_sessions` | Technique | session | indirect: via onboarding_invitation_id→onboarding_invitations |
| `onboarding_uploads` | **Omission métier** | core | company_id |
| `onboarding_values` | **Omission métier** | core | indirect: via field_definition_id→field_definitions |
| `organization_preset_applications` | Technique | trace d'application | company_id |
| `payment_refunds` | **Omission métier** | billing | company_id |
| `payments` | **Omission métier** | billing | company_id |
| `payslip_import_batches` | **Omission métier** | core | company_id |
| `payslip_import_items` | **Omission métier** | core | company_id |
| `payslip_import_pages` | **Omission métier** | core | company_id |
| `payslip_quota_usage` | Interne Platform / commercial | quota commercial | company_id |
| `person_field_disclosures` | **Omission métier** | core | company_id |
| `plan_change_intents` | Interne Platform / commercial | intention commerciale | company_id |
| `platform_alerts` | Interne Platform / commercial | interne Platform | company_id |
| `platform_company_creations` | Interne Platform / commercial | interne Platform | company_id |
| `preset_applications` | Technique | trace d'application | company_id |
| `published_payslips` | Exporté | documents/payslips | company_id |
| `registration_funnel_events` | Technique | mesure d'inscription | company_id |
| `requirements` | **Omission métier** | core | company_id |
| `scheduled_debits` | Technique | échéancier technique | company_id |
| `security_alerts` | Interne Platform / commercial | interne sécurité | company_id |
| `shipments` | Exporté | logistics/shipments.csv | company_id |
| `stored_files` | Exporté partiellement | fichiers des 4 familles de documents ; registre complet en P1b | company_id |
| `subscriptions` | Exporté | billing | company_id |
| `support_messages` | Interne Platform / commercial | support (idem) | indirect: via ticket_id→support_tickets |
| `support_tickets` | Interne Platform / commercial | support (exportable côté Company ? à trancher) | company_id |
| `usage_snapshots` | Dérivé / recalculable | agrégat | company_id |
| `webhook_deliveries` | Technique | journal de livraison | company_id |
| `webhook_subscriptions` | Exclu — secret | secret de signature | company_id |
| `workflow_execution_logs` | Technique | journal d'exécution | company_id |
| `workflow_rules` | **Omission métier** | core | company_id |
| `workforce_absence_documents` | **Omission métier** | workforce | company_id |
| `workforce_absence_events` | **Omission métier** | workforce | company_id |
| `workforce_act_rates` | **Omission métier** | workforce | company_id |
| `workforce_act_records` | **Omission métier** | workforce | company_id |
| `workforce_act_types` | **Omission métier** | workforce | company_id |
| `workforce_activity_presets` | **Omission métier** | workforce | company_id |
| `workforce_announcement_receipts` | **Omission métier** | workforce | company_id |
| `workforce_announcements` | **Omission métier** | workforce | company_id |
| `workforce_compensation_plans` | **Omission métier** | workforce | company_id |
| `workforce_contract_amendments` | **Omission métier** | workforce | company_id |
| `workforce_coverage_categories` | **Omission métier** | workforce | company_id |
| `workforce_coverage_requirements` | **Omission métier** | workforce | company_id |
| `workforce_day_declarations` | **Omission métier** | workforce | company_id |
| `workforce_departments` | Exporté partiellement | nom seulement, dans employees.csv | company_id |
| `workforce_discipline_case_documents` | **Omission métier** | workforce | company_id |
| `workforce_discipline_case_events` | **Omission métier** | workforce | company_id |
| `workforce_discipline_cases` | **Omission métier** | workforce — disciplinaire : sensible | company_id |
| `workforce_discipline_fact_events` | **Omission métier** | workforce | company_id |
| `workforce_discipline_facts` | **Omission métier** | workforce | company_id |
| `workforce_discipline_rules` | **Omission métier** | workforce | company_id |
| `workforce_discipline_sanctions` | **Omission métier** | workforce | company_id |
| `workforce_discipline_settings` | **Omission métier** | workforce | company_id |
| `workforce_dsn_declarations` | **Omission métier** | workforce | company_id |
| `workforce_dsn_submission_locks` | Technique | verrou | indirect: via declaration_id→workforce_dsn_declarations |
| `workforce_employee_functions` | **Omission métier** | workforce | company_id |
| `workforce_employee_tax_profiles` | **Omission métier** | workforce | company_id |
| `workforce_employees` | Exporté | workforce/employees.csv | company_id |
| `workforce_employment_contracts` | Exporté | workforce/contracts.csv | company_id |
| `workforce_establishments` | **Omission métier** | workforce | company_id |
| `workforce_exit_documents` | **Omission métier** | workforce | company_id |
| `workforce_exit_settlement_items` | **Omission métier** | workforce | company_id |
| `workforce_exit_settlements` | **Omission métier** | workforce | company_id |
| `workforce_expenses` | **Omission métier** | workforce | company_id |
| `workforce_favorites` | Technique | préférence d'affichage | company_id |
| `workforce_job_roles` | Exporté partiellement | nom seulement, dans employees.csv | company_id |
| `workforce_leave_balances` | Dérivé / recalculable | cache recalculable du grand livre | company_id |
| `workforce_leave_ledger_entries` | **Omission métier** | workforce | company_id |
| `workforce_leave_requests` | Exporté | time/leaves | company_id |
| `workforce_leave_types` | **Omission métier** | workforce | company_id |
| `workforce_onboardings` | **Omission métier** | workforce | company_id |
| `workforce_payroll_calculations` | **Omission métier** | workforce | company_id |
| `workforce_payroll_lines` | **Omission métier** | workforce | company_id |
| `workforce_payroll_runs` | **Omission métier** | workforce | company_id |
| `workforce_payroll_ytd_snapshots` | Dérivé / recalculable | cumuls recalculables (à exporter avec la paie ? à trancher) | company_id |
| `workforce_planning_notification_outbox` | Technique | outbox | company_id |
| `workforce_planning_operations` | **Omission métier** | workforce | company_id |
| `workforce_presence_detection_states` | Dérivé / recalculable | état de détection | company_id |
| `workforce_presence_incident_events` | **Omission métier** | workforce | company_id |
| `workforce_presence_incidents` | **Omission métier** | workforce | company_id |
| `workforce_referral_settings` | **Omission métier** | workforce | company_id |
| `workforce_referrals` | **Omission métier** | workforce | company_id |
| `workforce_request_escalations` | **Omission métier** | workforce | company_id |
| `workforce_schedule_templates` | **Omission métier** | workforce | company_id |
| `workforce_scheduled_activities` | **Omission métier** | workforce | company_id |
| `workforce_shift_swaps` | **Omission métier** | workforce | company_id |
| `workforce_shifts` | Exporté | time/planning | company_id |
| `workforce_signature_certificates` | Exclu — secret | clés de certificat | company_id |
| `workforce_signature_enrollments` | **Omission métier** | workforce | company_id |
| `workforce_signature_events` | **Omission métier** | workforce | company_id |
| `workforce_signature_requests` | **Omission métier** | workforce | company_id |
| `workforce_signature_settings` | **Omission métier** | workforce | company_id |
| `workforce_signature_signers` | **Omission métier** | workforce | company_id |
| `workforce_time_entries` | Exporté | time entries + breaks | company_id |
| `workforce_time_entry_breaks` | Exporté | time/breaks | company_id |
| `workforce_time_entry_positions` | **Omission métier** | workforce — géolocalisation : sensible | company_id |
| `workforce_time_policies` | **Omission métier** | workforce | company_id |
| `workforce_time_policy_assignments` | **Omission métier** | workforce | company_id |
| `workforce_time_regularizations` | **Omission métier** | workforce | company_id |
| `workforce_timesheet_lines` | Exporté | time/daily | company_id |
| `workforce_timesheet_periods` | **Omission métier** | workforce | company_id |
| `workforce_week_template_lines` | **Omission métier** | workforce | company_id |
| `workforce_week_templates` | **Omission métier** | workforce | company_id |
| `workforce_work_incident_documents` | **Omission métier** | workforce | company_id |
| `workforce_work_incident_events` | **Omission métier** | workforce | company_id |
| `workforce_work_incidents` | **Omission métier** | workforce | company_id |
| `workforce_work_locations` | **Omission métier** | workforce | company_id |
| `workforce_workload_reviews` | **Omission métier** | workforce | company_id |

## 4. Points à trancher (avant P1b)

- `notification_events`, `support_tickets`/`support_messages`, `integration_external_ids`, `workforce_payroll_ytd_snapshots` : historique utile à l'entreprise ou technique ?
- `api_clients`, `webhook_subscriptions`, `integration_connections` : exporter la **configuration** sans le secret (nom, portée, URL) ou rien ?
- Données `sensitive` (discipline, santé, incidents de travail, absences justifiées) : inclusion explicite et autorisation renforcée (recommandation ChatGPT, **décision du propriétaire**).
- Catégorie « Dérivé / recalculable » : jamais une source ; exportée seulement si l'entreprise ne peut pas la recalculer hors Leezr (cumuls de paie).
- Une exclusion « Technique » ne doit masquer aucune donnée métier : la liste `NOT_EXPORTED` de P1b sera fermée, motivée et testée (invariant de couverture).
