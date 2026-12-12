# P1-0 — Cartographie des données tenant et couverture de l'export (lecture seule)

> 2026-12-12 · DEV local (`leezr`, migrations à jour) · **aucun code, aucun changement du contenu exporté**. Mesure reproductible (`scripts/data-extract/p1-0-facts.php` puis `p1-0-render.py`) : `information_schema` (colonnes, clés étrangères en chaîne), modèles Eloquent (`getTable()`, `morphTo`, `BelongsToCompany`) et lecture des colonnes des tables sans clé étrangère. Classification **proposée** pour revue (ChatGPT, puis propriétaire pour la politique des données sensibles).

## 1. Méthode et périmètre

- 276 tables. **197 rattachées à une entreprise** : 175 par `company_id`, 14 par clé étrangère en chaîne, et 8 **hors clé étrangère** trouvées à la lecture des colonnes (`companies` = racine ; `users`, `sessions`, jetons et préférences = le **membre** ; `email_attachments` via `email_log_id` sans contrainte).
- 34 tables ont des relations **polymorphes** (`*_type` / `*_id`) : elles sont listées par table (colonne Relations) ; un fournisseur doit résoudre la cible et ne jamais exporter une cible d'une autre entreprise.
- Les fichiers sont référencés de deux façons : registre `stored_files` (ADR-963) **et** colonnes de chemin propres à 16 tables (`file_path`, `path`, `receipt_path`, `signed_document_path`…). Les deux sont listés.
- 202 colonnes JSON dans le périmètre : exportées **avec la ligne** qui les porte (sérialisées), jamais seules ; leurs clés doivent être documentées par le fournisseur (P1b).
- 0 suppression logique (`deleted_at`) dans le périmètre tenant : l'historique est conservé par statuts (annulé, résilié, remplacé), à exporter tel quel.
- Hors mesure : les tables du chantier Device Manager / Live Cockpit (Claude Code 2) n'existent pas encore dans ce schéma ; elles entreront dans l'invariant de couverture avec eux.

## 2. Les deux axes (validés par ChatGPT)

- **Nature** : business · personal · sensitive · derived_recomputable · technical · secret · platform_internal · shared_reference. La **sensibilité** est portée à part (sensitive : santé, disciplinaire, géolocalisation, NIR / fiscalité ; confidential : rémunération et paie ; personal).
- **Couverture** : covered · partially_covered · missing · excluded · unclassified. Une table classée n'est pas pour autant couverte.

## 3. Mesure de couverture de l'export historique

| Couverture | Tables tenant |
|---|---|
| missing | 125 |
| excluded | 58 |
| partially_covered | 12 |
| covered | 9 |

| Nature | Tables tenant |
|---|---|
| business | 66 |
| personal | 52 |
| technical | 36 |
| sensitive | 17 |
| platform_internal | 16 |
| shared_reference | 8 |
| secret | 6 |
| derived_recomputable | 3 |

**Constat** : sur 204 structures tenant (et référentiels nécessaires), l'export complet actuel en couvre **9 entièrement et 12 partiellement** ; **125 sont absentes** alors qu'elles relèvent légitimement de l'entreprise. Le ZIP « complet » n'est donc pas exhaustif : P1c devra l'indiquer explicitement dans le manifeste.

## 4. Matrice des fournisseurs par module (proposée)

| Module fournisseur | covered | partially | missing |
|---|---|---|---|
| Core | 0 | 0 | 2 |
| Core/Audit | 1 | 0 | 0 |
| Core/Automation | 0 | 0 | 1 |
| Core/Billing | 0 | 2 | 9 |
| Core/Conventions | 0 | 0 | 2 |
| Core/Documents | 1 | 0 | 0 |
| Core/Email | 0 | 0 | 1 |
| Core/Fields | 0 | 0 | 6 |
| Core/Integrations | 0 | 0 | 4 |
| Core/Models | 0 | 3 | 0 |
| Core/Modules | 0 | 0 | 3 |
| Core/Notifications | 0 | 0 | 1 |
| Core/Policies | 0 | 0 | 1 |
| Core/Storage | 0 | 1 | 0 |
| Core/Support | 0 | 0 | 2 |
| Core/Workforce | 0 | 0 | 1 |
| Workforce/Onboarding | 0 | 0 | 3 |
| app/Company/RBAC | 0 | 0 | 1 |
| assistant (IA) | 0 | 0 | 3 |
| documents | 3 | 0 | 10 |
| logistics | 1 | 0 | 0 |
| workforce | 0 | 4 | 2 |
| workforce · Absences | 0 | 0 | 2 |
| workforce · Actes | 0 | 0 | 5 |
| workforce · Annonces | 0 | 0 | 2 |
| workforce · Arrivées | 0 | 0 | 1 |
| workforce · Charge | 0 | 0 | 1 |
| workforce · Congés | 0 | 1 | 4 |
| workforce · Cooptation | 0 | 0 | 2 |
| workforce · Demandes | 0 | 0 | 1 |
| workforce · Discipline | 0 | 0 | 7 |
| workforce · Déclarations | 0 | 0 | 1 |
| workforce · Incidents | 0 | 0 | 3 |
| workforce · Lieux | 0 | 0 | 1 |
| workforce · Notes de frais | 0 | 0 | 1 |
| workforce · Paie | 0 | 0 | 7 |
| workforce · Paie (import) | 0 | 0 | 3 |
| workforce · Planning | 0 | 1 | 9 |
| workforce · Présence | 0 | 0 | 2 |
| workforce · Signature | 0 | 0 | 6 |
| workforce · Sorties | 0 | 0 | 3 |
| workforce · Temps | 3 | 0 | 5 |

Le Core ne porte que l'orchestrateur et ses propres données (entreprise, membres, rôles, audit, fichiers, facturation de l'entreprise) ; chaque module porte son fournisseur (contrat ADR P1).

## 5. Données sensibles et confidentielles

- `field_values` — sensitive : selon le champ (person_field_disclosures)
- `payslip_import_batches` — confidential : rémunération / paie
- `payslip_import_items` — confidential : rémunération / paie
- `payslip_import_pages` — confidential : rémunération / paie
- `published_payslips` — confidential : rémunération / paie
- `workforce_absence_documents` — sensitive : justificatifs d'absence (santé)
- `workforce_absence_events` — sensitive : cycle des justificatifs d'absence
- `workforce_act_rates` — confidential : rémunération / paie
- `workforce_act_records` — confidential : rémunération / paie
- `workforce_compensation_plans` — confidential : rémunération / paie
- `workforce_discipline_case_documents` — sensitive : disciplinaire
- `workforce_discipline_case_events` — sensitive : disciplinaire
- `workforce_discipline_cases` — sensitive : disciplinaire
- `workforce_discipline_fact_events` — sensitive : disciplinaire
- `workforce_discipline_facts` — sensitive : disciplinaire
- `workforce_discipline_rules` — sensitive : disciplinaire
- `workforce_discipline_sanctions` — sensitive : disciplinaire
- `workforce_discipline_settings` — sensitive : disciplinaire
- `workforce_dsn_declarations` — confidential : rémunération / paie
- `workforce_employee_tax_profiles` — sensitive : fiscalité / NIR
- `workforce_exit_settlement_items` — confidential : rémunération / paie
- `workforce_exit_settlements` — confidential : rémunération / paie
- `workforce_leave_requests` — sensitive : motif et arrêt maladie (stoppage) — colonnes sensibles
- `workforce_payroll_calculations` — confidential : rémunération / paie
- `workforce_payroll_lines` — confidential : rémunération / paie
- `workforce_payroll_runs` — confidential : rémunération / paie
- `workforce_payroll_ytd_snapshots` — confidential : rémunération / paie
- `workforce_time_entry_positions` — sensitive : géolocalisation
- `workforce_work_incident_documents` — sensitive : accident / incident du travail (santé)
- `workforce_work_incident_events` — sensitive : accident / incident du travail (santé)
- `workforce_work_incidents` — sensitive : accident / incident du travail (santé)

Politique **proposée** (recommandation ChatGPT, **décision du propriétaire**) : hors de l'export standard ; inclusion explicite, permission métier et réauthentification ; jamais un accès implicite du seul fait d'être propriétaire ; le manifeste dit ce qui est inclus, exclu ou inaccessible.

## 6. Exclusions motivées

- `ai_request_logs` (technical) — journal technique IA
- `ai_tool_calls` (technical) — journal technique IA
- `api_idempotency_keys` (secret) — clé technique d'API
- `api_request_logs` (technical) — journal technique d'API
- `api_tokens` (secret) — jeton d'API (hash)
- `billable_events` (platform_internal) — événements facturables internes
- `billing_checkout_sessions` (platform_internal) — session de paiement
- `billing_coupon_usages` (platform_internal) — usage de coupon commercial
- `billing_covered_intervals` (platform_internal) — dérivé de facturation
- `billing_expected_confirmations` (technical) — attente de confirmation de paiement
- `billing_invoice_line_analytics` (platform_internal) — analytique Platform
- `billing_runs` (technical) — exécutions
- `billing_spend_intents` (platform_internal) — intention de paiement
- `billing_watermarks` (platform_internal) — curseur de facturation
- `company_dashboard_layouts` (technical) — préférence d'affichage
- `company_dashboard_widget_suggestions` (technical) — suggestion calculée
- `company_data_exports` (technical) — les exports eux-mêmes
- `company_event_sequences` (technical) — séquence technique
- `company_module_activation_reasons` (technical) — raisons d'activation
- `company_module_setups` (technical) — état d'installation
- `company_modules` (technical) — cache d'activation (ModuleGate fait foi)
- `company_preset_snapshots` (technical) — instantané technique
- `company_sequences` (technical) — compteur de numérotation
- `company_storage_usage` (technical) — compteur de stockage
- `domain_events` (technical) — outbox d'événements
- `email_attachments` (technical) — pièces des e-mails envoyés
- `email_logs` (technical) — journal d'envoi (contenu = notifications)
- `event_consumptions` (technical) — consommation d'événements
- `financial_ledger_entries` (platform_internal) — comptabilité Platform
- `financial_periods` (platform_internal) — comptabilité Platform
- `financial_snapshots` (platform_internal) — agrégat Platform
- `integration_inbound_events` (technical) — file entrante
- `integration_sync_conflicts` (technical) — conflits de synchronisation (résolus dans les données)
- `integration_sync_items` (technical) — file de synchronisation
- `integration_sync_runs` (technical) — exécutions de synchronisation
- `module_automation_states` (technical) — état de reprise P0
- `notification_preferences` (technical) — préférence du membre
- `onboarding_sessions` (technical) — session d'accueil
- `organization_preset_applications` (technical) — trace d'application de preset
- `password_reset_tokens` (secret) — jeton de réinitialisation
- `payslip_quota_usage` (platform_internal) — quota commercial
- `personal_access_tokens` (secret) — jeton
- `plan_change_intents` (platform_internal) — intention commerciale
- `platform_alerts` (platform_internal) — alerte Platform
- `platform_company_creations` (platform_internal) — trace de création Platform
- `preset_applications` (technical) — trace d'application de preset
- `registration_funnel_events` (technical) — mesure d'inscription
- `scheduled_debits` (technical) — échéancier de prélèvement technique
- `security_alerts` (platform_internal) — alerte sécurité interne
- `sessions` (secret) — session
- `two_factor_credentials` (secret) — secret 2FA
- `usage_snapshots` (platform_internal) — agrégat d'usage
- `webhook_deliveries` (technical) — journal de livraison
- `workflow_execution_logs` (technical) — journal d'exécution des règles
- `workforce_dsn_submission_locks` (technical) — verrou
- `workforce_favorites` (technical) — préférence d'affichage
- `workforce_planning_notification_outbox` (technical) — outbox
- `workforce_presence_detection_states` (technical) — état de détection

**Tables mixtes** (jamais exclues entières : projection explicite des colonnes autorisées, jamais `SELECT *`) :

- `integration_connections` — sans credentials
- `webhook_subscriptions` — sans secret
- `api_clients` — sans clés / hashes
- `workforce_work_locations` — sans qr_secret
- `workforce_signature_signers` — sans token_hash, token_*, signing_prep*
- `onboarding_invitations` — sans token_hash, code_hash
- `workforce_referrals` — sans token_hash
- `company_payment_customers` — sans identifiants prestataire
- `company_payment_profiles` — sans jetons de moyen de paiement
- `users` — sans password, remember_token
- `workforce_signature_certificates` — sans clé privée / matériel de certificat

## 7. Données dérivées

- `workforce_leave_balances` — cache des soldes : exclure le cache, mais restituer un solde par personne et par type calculé depuis le grand livre (valeur métier)
- `workforce_payroll_ytd_snapshots` — cumuls annuels de paie : recalculables, mais utiles hors Leezr → export conseillé
- `workforce_timesheet_lines` — jour calculé depuis les pointages, déjà exporté (valeur métier)
- Règle : un agrégat ne remplace jamais la source historique (le grand livre des congés est exporté, le solde en est une restitution).

## 8. Datasets manquants proposés (pour P1b, après revue)

- **workforce · Congés** : types de congés, grand livre (source des soldes), soldes restitués, régularisations (ADR-965.3).
- **workforce · Absences / Incidents / Discipline** (sensibles) : absences et leurs justificatifs (fichiers), incidents du travail, faits / dossiers / sanctions disciplinaires (fichiers).
- **workforce · Paie / Actes / Sorties** (confidentiels) : exécutions et lignes de paie, cumuls, plans de rémunération, DSN (fichiers et accusés), actes et tarifs, soldes de tout compte.
- **workforce · Signature** : demandes, signataires (sans jetons), événements, documents signés (fichiers).
- **workforce · Planning / Temps** : modèles, semaines types, besoins de couverture, échanges de postes, régularisations de temps, périodes de feuilles de temps, politiques de temps.
- **workforce · autres** : notes de frais (justificatifs), déclarations de journée, arrivées, cooptation, annonces et accusés de lecture, établissements, fonctions, avenants.
- **Core / Billing de l'entreprise** : lignes de facture, avoirs, paiements, remboursements, portefeuille et mouvements, abonnements aux add-ons.
- **Core / Fields / Rôles / Documents** : définitions et valeurs des champs personnalisés (et historique), rôles et permissions, types / modèles / versions / demandes / campagnes de documents, exigences.
- **Assistant IA** : réglages, brouillons, consignes permanentes (à trancher : utile à l'entreprise ou technique).

## 9. Risques et cas particuliers

- **Polymorphes** : une cible d'une autre entreprise ne doit jamais être résolue (test d'isolement à deux entreprises, P1a).
- **Champs personnalisés** : `person_field_disclosures` décide qui voit quoi ; l'export doit respecter la même règle que l'écran.
- **Membres partagés** : un utilisateur peut appartenir à plusieurs entreprises ; seul le lien de **cette** entreprise est exporté.
- **Fichiers volumineux** : la limite actuelle consigne `over_size_budget` ; P1c découpera en volumes, jamais de troncature silencieuse.
- **Cohérence temporelle** : les jeux sont lus à des instants différents ; le manifeste donnera l'heure de lecture de chacun, sans prétendre à un instantané transactionnel.
- **À trancher** : `notification_events` (historique utile ?), `support_tickets` / `support_messages` (export côté entreprise ?), `integration_external_ids` (utile à une migration), `ai_*` (réglages et brouillons).

## 10. Cartographie table par table (périmètre tenant et référentiels)

| Table | Module | Portée | Rattachement | Nature | Sensibilité | Fournisseur | Dataset | Couverture | Colonnes métier manquantes | Relations | Fichiers / JSON | Exclusion / remarque |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| `ai_assistant_settings` | assistant (IA) | tenant | company_id | business | — | assistant (IA) | proposé : assistant-(ia)/ai_assistant_settings.csv | missing | — | company_id→companies, enabled_by→users | — | — |
| `ai_drafts` | assistant (IA) | tenant | company_id | business | — | assistant (IA) | proposé : assistant-(ia)/ai_drafts.csv | missing | — | company_id→companies, user_id→users | JSON: payload | — |
| `ai_request_logs` | assistant (IA) | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | JSON: metadata | journal technique IA |
| `ai_standing_orders` | assistant (IA) | tenant | company_id | business | — | assistant (IA) | proposé : assistant-(ia)/ai_standing_orders.csv | missing | — | company_id→companies, created_by→users | — | — |
| `ai_tool_calls` | assistant (IA) | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies, user_id→users | — | journal technique IA |
| `api_clients` | Core/Integrations | tenant | company_id | business | — | Core/Integrations | proposé : core/integrations/api_clients.csv | missing | — | company_id→companies, created_by→users | JSON: scopes, allowed_ips | table mixte : projection sans clés / hashes |
| `api_idempotency_keys` | Core/Integrations | tenant | fk api_client_id→api_clients | secret | — | — | — | excluded | — | api_client_id→api_clients | — | clé technique d'API |
| `api_request_logs` | Core/Integrations | tenant | company_id | technical | — | — | — | excluded | — | api_client_id→api_clients, company_id→companies | JSON: scopes_used | journal technique d'API |
| `api_tokens` | Core/Integrations | tenant | fk api_client_id→api_clients | secret | — | — | — | excluded | — | api_client_id→api_clients | — | jeton d'API (hash) |
| `billable_events` | Core/Billing | tenant | company_id | platform_internal | — | — | — | excluded | — | — | JSON: tax_context_snapshot | événements facturables internes |
| `billing_checkout_sessions` | Core/Billing | tenant | company_id | platform_internal | — | — | — | excluded | — | company_id→companies, subscription_id→subscriptions | JSON: metadata | session de paiement |
| `billing_coupon_usages` | Core/Billing | tenant | company_id | platform_internal | — | — | — | excluded | — | company_id→companies, coupon_id→billing_coupons, invoice_id→invoices | — | usage de coupon commercial |
| `billing_covered_intervals` | Core/Billing | tenant | company_id | platform_internal | — | — | — | excluded | — | — | — | dérivé de facturation |
| `billing_expected_confirmations` | Core/Billing | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | — | attente de confirmation de paiement |
| `billing_invoice_line_analytics` | Core/Billing | tenant | company_id | platform_internal | — | — | — | excluded | — | — | — | analytique Platform |
| `billing_runs` | Core/Billing | tenant | company_id | technical | — | — | — | excluded | — | — | — | exécutions |
| `billing_spend_intents` | Core/Billing | tenant | company_id | platform_internal | — | — | — | excluded | — | company_id→companies, draft_invoice_id→invoices, invoice_id→invoices, user_id→users | JSON: payload, quote, result | intention de paiement |
| `billing_watermarks` | Core/Billing | tenant | company_id | platform_internal | — | — | — | excluded | — | — | — | curseur de facturation |
| `companies` | Core/Models | tenant | hors FK: racine du tenant | business | — | Core/Models | company.json | partially_covered | convention (default_convention_collective_id, convention_*), org_profile_key, week_start_day, address_insee_code — exclues (décision commerciale Platform, pas une donnée de la société) : deferred_payment_allowed, deferred_payment_override, deferred_max_outstanding_cents, financial_freeze, suspension_reason | default_convention_collective_id→convention_collectives, market_key→markets | JSON: convention_basis | — |
| `company_addon_subscriptions` | Core/Billing | tenant | company_id | business | — | Core/Billing | proposé : core/billing/company_addon_subscriptions.csv | missing | — | company_id→companies | — | — |
| `company_audit_logs` | Core/Audit | tenant | company_id | business | — | Core/Audit | audit/company_audit_log.csv | covered | ip_address / user_agent exclus volontairement (manifeste) | company_id→companies ; polymorphe: actor, target | JSON: diff_before, diff_after, metadata | — |
| `company_convention_evidence` | Core/Conventions | tenant | company_id | business | — | Core/Conventions | proposé : core/conventions/company_convention_evidence.csv | missing | — | company_id→companies | JSON: declared_idcc, head_office_idcc | — |
| `company_dashboard_layouts` | Dashboard/CompanyDashboardLayout.php | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies, company_role_id→company_roles, user_id→users | JSON: layout_json | préférence d'affichage |
| `company_dashboard_widget_suggestions` | Dashboard/CompanyDashboardWidgetSuggestion.php | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | — | suggestion calculée |
| `company_data_exports` | Core/DataExport | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies, recipient_user_id→users, requested_by_user_id→users | disk, path ; JSON: manifest | les exports eux-mêmes |
| `company_document_settings` | documents | tenant | company_id | business | — | documents | proposé : documents/company_document_settings.csv | missing | — | company_id→companies | JSON: reminder_policy, ai_features | — |
| `company_documents` | documents | tenant | company_id | business | — | documents | documents/company + index | covered | — | company_id→companies, document_type_id→document_types, uploaded_by→users | file_path ; JSON: ai_analysis, ai_insights | — |
| `company_event_sequences` | Core | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | — | séquence technique |
| `company_jobdomain` | Core | tenant | company_id | business | — | Core | proposé : core/company_jobdomain.csv | missing | — | company_id→companies, jobdomain_id→jobdomains | — | — |
| `company_module_activation_reasons` | Core/Modules | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | — | raisons d'activation |
| `company_module_field_mappings` | Core/Modules | tenant | company_id | business | — | Core/Modules | proposé : core/modules/company_module_field_mappings.csv | missing | — | company_id→companies, confirmed_by→users, field_definition_id→field_definitions | — | — |
| `company_module_setups` | Core/Modules | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies, configured_by→users | JSON: completed_steps, pending_access | état d'installation |
| `company_modules` | Core/Modules | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | JSON: config_json | cache d'activation (ModuleGate fait foi) |
| `company_payment_customers` | Core/Billing | tenant | company_id | business | — | Core/Billing | proposé : core/billing/company_payment_customers.csv | missing | — | company_id→companies | JSON: metadata | table mixte : projection sans identifiants prestataire |
| `company_payment_profiles` | Core/Billing | tenant | company_id | business | — | Core/Billing | proposé : core/billing/company_payment_profiles.csv | missing | — | company_id→companies | JSON: metadata | table mixte : projection sans jetons de moyen de paiement |
| `company_payroll_rule_overrides` | Core/Workforce | tenant | company_id | business | — | Core/Workforce | proposé : core/workforce/company_payroll_rule_overrides.csv | missing | — | company_id→companies | JSON: value | — |
| `company_permissions` | app/Company/RBAC | platform/global | — | shared_reference | — | — | — | missing | — | — | — | référentiel des permissions (interpréter les rôles) |
| `company_policies` | Core/Policies | tenant | company_id | business | — | Core/Policies | proposé : core/policies/company_policies.csv | missing | — | company_id→companies | JSON: value, metadata | — |
| `company_preset_snapshots` | Core/Jobdomains | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | JSON: roles_snapshot | instantané technique |
| `company_role_permission` | Core | tenant | fk company_role_id→company_roles | shared_reference | — | Core | proposé : core/company_role_permission.csv | missing | — | company_permission_id→company_permissions, company_role_id→company_roles | — | pivot rôle ↔ permission |
| `company_roles` | app/Company/RBAC | tenant | company_id | business | — | app/Company/RBAC | proposé : app/company/rbac/company_roles.csv | missing | — | company_id→companies | JSON: required_tags, field_config, doc_config | — |
| `company_sequences` | Core | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | — | compteur de numérotation |
| `company_storage_usage` | Core/Storage | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | JSON: by_category | compteur de stockage |
| `company_wallet_transactions` | Core/Billing | tenant | fk wallet_id→company_wallets | business | — | Core/Billing | proposé : core/billing/company_wallet_transactions.csv | missing | — | wallet_id→company_wallets ; polymorphe: source, actor | JSON: metadata | — |
| `company_wallets` | Core/Billing | tenant | company_id | business | — | Core/Billing | proposé : core/billing/company_wallets.csv | missing | — | company_id→companies | — | — |
| `convention_change_impacts` | Core/Conventions | tenant | company_id | business | — | Core/Conventions | proposé : core/conventions/convention_change_impacts.csv | missing | — | company_id→companies, convention_change_id→convention_changes | JSON: detail | — |
| `convention_collectives` | Core/Conventions | platform/global | — | shared_reference | — | — | — | missing | — | market_key→markets | JSON: activity_criteria, metadata | référentiel des conventions (IDCC, libellé) |
| `credit_notes` | Core/Billing | tenant | company_id | business | — | Core/Billing | proposé : core/billing/credit_notes.csv | missing | — | company_id→companies, invoice_id→invoices, wallet_transaction_id→company_wallet_transactions | JSON: billing_snapshot, metadata | — |
| `document_campaign_recipients` | documents | tenant | company_id | personal | personal | documents | proposé : documents/document_campaign_recipients.csv | missing | — | company_id→companies, document_campaign_id→document_campaigns ; polymorphe: document_subject | — | — |
| `document_campaigns` | documents | tenant | company_id | business | — | documents | proposé : documents/document_campaigns.csv | missing | — | company_id→companies, created_by→users, document_type_id→document_types | JSON: targeting, reminder_policy | — |
| `document_request_events` | documents | tenant | company_id | business | — | documents | proposé : documents/document_request_events.csv | missing | — | actor_id→users, company_id→companies, document_request_id→document_requests | JSON: metadata | — |
| `document_requests` | documents | tenant | company_id | personal | personal | documents | proposé : documents/document_requests.csv | missing | — | company_id→companies, document_type_id→document_types, reviewer_id→users, user_id→users ; polymorphe: document_subject | — | — |
| `document_templates` | documents | tenant | company_id | business | — | documents | proposé : documents/document_templates.csv | missing | — | company_id→companies, platform_template_id→document_templates | JSON: variables_schema, metadata | — |
| `document_type_activations` | documents | tenant | company_id | business | — | documents | proposé : documents/document_type_activations.csv | missing | — | company_id→companies, document_type_id→document_types | — | — |
| `document_types` | documents | tenant | company_id | business | — | documents | proposé : documents/document_types.csv | missing | — | company_id→companies | JSON: validation_rules | — |
| `document_versions` | documents | tenant | company_id | business | — | documents | proposé : documents/document_versions.csv | missing | — | company_id→companies ; polymorphe: documentable, subject | file_path ; JSON: metadata | — |
| `domain_events` | Core/Live | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies ; polymorphe: resource | JSON: audience, payload | outbox d'événements |
| `email_attachments` | Core/Email | tenant | hors FK: email_log_id→email_logs (sans FK) | technical | — | — | — | excluded | — | — | disk, path | pièces des e-mails envoyés |
| `email_logs` | Core/Email | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies, thread_id→email_threads | JSON: headers, metadata | journal d'envoi (contenu = notifications) |
| `email_threads` | Core/Email | tenant | company_id | business | — | Core/Email | proposé : core/email/email_threads.csv | missing | — | company_id→companies | JSON: labels | — |
| `event_consumptions` | Core | tenant | fk domain_event_id→domain_events | technical | — | — | — | excluded | — | domain_event_id→domain_events | — | consommation d'événements |
| `field_activations` | Core/Fields | tenant | company_id | business | — | Core/Fields | proposé : core/fields/field_activations.csv | missing | — | company_id→companies, field_definition_id→field_definitions | — | — |
| `field_definitions` | Core/Fields | tenant | company_id | business | — | Core/Fields | proposé : core/fields/field_definitions.csv | missing | — | company_id→companies | JSON: translations, validation_rules, options, visibility_roles | — |
| `field_value_changes` | Core/Fields | tenant | company_id | personal | personal | Core/Fields | proposé : core/fields/field_value_changes.csv | missing | — | company_id→companies, field_definition_id→field_definitions ; polymorphe: model | JSON: old_value, new_value | — |
| `field_values` | Core/Fields | tenant | fk field_definition_id→field_definitions | sensitive | sensitive : selon le champ (person_field_disclosures) | Core/Fields | proposé : core/fields/field_values.csv | missing | — | field_definition_id→field_definitions ; polymorphe: model | JSON: value | — |
| `financial_ledger_entries` | Core/Billing | tenant | company_id | platform_internal | — | — | — | excluded | — | polymorphe: reference | JSON: metadata | comptabilité Platform |
| `financial_periods` | Core/Billing | tenant | company_id | platform_internal | — | — | — | excluded | — | — | — | comptabilité Platform |
| `financial_snapshots` | Core/Billing | tenant | company_id | platform_internal | — | — | — | excluded | — | company_id→companies ; polymorphe: entity | JSON: snapshot_data | agrégat Platform |
| `generated_documents` | documents | tenant | company_id | business | — | documents | documents/generated + index | covered | — | company_id→companies, document_template_id→document_templates, generated_by→users, member_document_id→member_documents ; polymorphe: subject | file_path ; JSON: generation_snapshot, signature_metadata, metadata | — |
| `integration_connections` | Core/Integrations | tenant | company_id | business | — | Core/Integrations | proposé : core/integrations/integration_connections.csv | missing | — | company_id→companies, created_by→users | JSON: settings | table mixte : projection sans credentials |
| `integration_external_ids` | Core/Integrations | tenant | company_id | business | — | Core/Integrations | proposé : core/integrations/integration_external_ids.csv | missing | — | company_id→companies, integration_connection_id→integration_connections ; polymorphe: resource | — | — |
| `integration_inbound_events` | Core/Integrations | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies, integration_connection_id→integration_connections | — | file entrante |
| `integration_sync_conflicts` | Core/Integrations | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies, integration_connection_id→integration_connections, resolved_by→users ; polymorphe: resource | JSON: diff | conflits de synchronisation (résolus dans les données) |
| `integration_sync_items` | Core/Integrations | tenant | fk integration_sync_run_id→integration_sync_runs | technical | — | — | — | excluded | — | integration_sync_run_id→integration_sync_runs | — | file de synchronisation |
| `integration_sync_runs` | Core/Integrations | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies, integration_connection_id→integration_connections, started_by→users | JSON: counts, plan | exécutions de synchronisation |
| `invoice_lines` | Core/Billing | tenant | fk invoice_id→invoices | business | — | Core/Billing | proposé : core/billing/invoice_lines.csv | missing | — | invoice_id→invoices | JSON: metadata | — |
| `invoices` | Core/Billing | tenant | company_id | business | — | Core/Billing | billing/invoices | partially_covered | lignes (invoice_lines), avoirs, paiements, remboursements, taxe et exonération | company_id→companies, coupon_id→billing_coupons, parent_invoice_id→invoices, subscription_id→subscriptions | JSON: billing_snapshot, metadata | — |
| `jobdomain_company_fields` | Core/Fields | tenant | fk field_definition_id→field_definitions | business | — | Core/Fields | proposé : core/fields/jobdomain_company_fields.csv | missing | — | field_definition_id→field_definitions, jobdomain_id→jobdomains | JSON: markets | — |
| `jobdomains` | Core/Jobdomains | platform/global | — | shared_reference | — | — | — | missing | — | — | JSON: terminology, convention_refs, default_modules, recommended_modules … | référentiel métier (clé) |
| `leave_accrual_regularisations` | workforce · Congés | tenant | company_id | business | — | workforce · Congés | proposé : congés/leave_accrual_regularisations.csv | missing | — | company_id→companies, decided_by→users | JSON: excluded_employee_ids | — |
| `legal_statuses` | Core/Markets | platform/global | — | shared_reference | — | — | — | missing | — | market_key→markets | — | référentiel des statuts juridiques |
| `markets` | Core/Markets | platform/global | — | shared_reference | — | — | — | missing | — | — | JSON: admitted_timezones | référentiel Market (clé) |
| `member_documents` | documents | tenant | company_id | personal | personal | documents | documents/personnel + index | covered | — | company_id→companies, document_type_id→document_types, parent_document_id→member_documents, uploaded_by→users … ; polymorphe: document_subject | file_path ; JSON: generation_snapshot, ai_analysis, ai_insights, ai_suggestions | — |
| `memberships` | Core/Models | tenant | company_id | personal | personal | Core/Models | members.csv | partially_covered | company_role_id (rôle détaillé via company_roles), invitations (statut/dates), suspension_reason | company_id→companies, company_role_id→company_roles, invited_by→users, suspended_by→users … | — | — |
| `module_automation_states` | Core | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | — | état de reprise P0 |
| `module_contribution_decisions` | Core/Modules | tenant | company_id | business | — | Core/Modules | proposé : core/modules/module_contribution_decisions.csv | missing | — | company_id→companies | — | — |
| `module_contributions` | Core/Modules | tenant | fk document_type_id→document_types | business | — | Core/Modules | proposé : core/modules/module_contributions.csv | missing | — | document_type_id→document_types, field_definition_id→field_definitions | JSON: payload | — |
| `notification_events` | Core/Notifications | tenant | company_id | business | — | Core/Notifications | proposé : core/notifications/notification_events.csv | missing | — | company_id→companies ; polymorphe: recipient | JSON: data | — |
| `notification_preferences` | Core/Notifications | membre (personne) | hors FK: user_id (préférence du membre) | technical | — | — | — | excluded | — | user_id→users | JSON: channels | préférence du membre |
| `notification_topics` | Core/Notifications | platform/global | — | shared_reference | — | — | — | missing | — | — | JSON: default_channels | référentiel des sujets |
| `onboarding_invitations` | Workforce/Onboarding | tenant | company_id | personal | personal | Workforce/Onboarding | proposé : workforce/onboarding/onboarding_invitations.csv | missing | — | company_id→companies | JSON: snapshot, snapshot_history | table mixte : projection sans token_hash, code_hash |
| `onboarding_sessions` | Workforce/Onboarding | tenant | fk onboarding_invitation_id→onboarding_invitations | technical | personal | — | — | excluded | — | onboarding_invitation_id→onboarding_invitations | — | session d'accueil |
| `onboarding_uploads` | Workforce/Onboarding | tenant | company_id | personal | personal | Workforce/Onboarding | proposé : workforce/onboarding/onboarding_uploads.csv | missing | — | company_id→companies, onboarding_invitation_id→onboarding_invitations | JSON: files | — |
| `onboarding_values` | Workforce/Onboarding | tenant | fk field_definition_id→field_definitions | personal | personal | Workforce/Onboarding | proposé : workforce/onboarding/onboarding_values.csv | missing | — | field_definition_id→field_definitions, onboarding_invitation_id→onboarding_invitations | JSON: value | — |
| `organization_preset_applications` | Workforce/Organization | tenant | company_id | technical | — | — | — | excluded | — | — | JSON: summary | trace d'application de preset |
| `password_reset_tokens` | Core | membre (personne) | hors FK: email du membre | secret | — | — | — | excluded | — | — | — | jeton de réinitialisation |
| `payment_refunds` | Core/Billing | tenant | company_id | business | — | Core/Billing | proposé : core/billing/payment_refunds.csv | missing | — | company_id→companies, contradiction_resolved_by→platform_users, credit_note_id→credit_notes, invoice_id→invoices … | — | — |
| `payments` | Core/Billing | tenant | company_id | business | — | Core/Billing | proposé : core/billing/payments.csv | missing | — | company_id→companies, invoice_id→invoices, subscription_id→subscriptions | JSON: metadata | — |
| `payslip_import_batches` | workforce · Paie (import) | tenant | company_id | personal | confidential : rémunération / paie | workforce · Paie (import) | proposé : paie-(import)/payslip_import_batches.csv | missing | — | company_id→companies, created_by→users | JSON: source_files, errors | — |
| `payslip_import_items` | workforce · Paie (import) | tenant | company_id | personal | confidential : rémunération / paie | workforce · Paie (import) | proposé : paie-(import)/payslip_import_items.csv | missing | — | company_id→companies, payslip_import_batch_id→payslip_import_batches | file_path, source_file_path ; JSON: page_numbers, match_candidates | — |
| `payslip_import_pages` | workforce · Paie (import) | tenant | company_id | personal | confidential : rémunération / paie | workforce · Paie (import) | proposé : paie-(import)/payslip_import_pages.csv | missing | — | company_id→companies, payslip_import_batch_id→payslip_import_batches | source_file_path | — |
| `payslip_quota_usage` | Core/Documents | tenant | company_id | platform_internal | — | — | — | excluded | — | company_id→companies | — | quota commercial |
| `person_field_disclosures` | Core/Fields | tenant | company_id | personal | personal | Core/Fields | proposé : core/fields/person_field_disclosures.csv | missing | — | company_id→companies, field_definition_id→field_definitions, user_id→users | — | — |
| `personal_access_tokens` | Core | membre (personne) | hors FK: tokenable (membre) | secret | — | — | — | excluded | — | polymorphe: tokenable | — | jeton |
| `plan_change_intents` | Core/Billing | tenant | company_id | platform_internal | — | — | — | excluded | — | company_id→companies | JSON: proration_snapshot | intention commerciale |
| `plans` | Core/Plans | platform/global | — | shared_reference | — | — | — | missing | — | — | JSON: feature_labels, limits | catalogue des plans |
| `platform_alerts` | Core/Alerts | tenant | company_id | platform_internal | — | — | — | excluded | — | acknowledged_by→platform_users, company_id→companies ; polymorphe: target | JSON: metadata | alerte Platform |
| `platform_company_creations` | Platform/Companies | tenant | company_id | platform_internal | — | — | — | excluded | — | company_id→companies, platform_user_id→platform_users | JSON: decisions, initialization | trace de création Platform |
| `preset_applications` | Core/Presets | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | JSON: selection, summary | trace d'application de preset |
| `published_payslips` | Core/Documents | tenant | company_id | personal | confidential : rémunération / paie | Core/Documents | documents/payslips + index | covered | — | company_id→companies, created_by→users, revoked_by→users ; polymorphe: document_subject | file_path | — |
| `registration_funnel_events` | Core/Registration | tenant | company_id | technical | — | — | — | excluded | — | — | JSON: metadata | mesure d'inscription |
| `requirements` | documents | tenant | company_id | business | — | documents | proposé : documents/requirements.csv | missing | — | company_id→companies, derived_from_id→requirements, document_type_id→document_types, field_definition_id→field_definitions | JSON: applicability | — |
| `scheduled_debits` | Core/Billing | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies, invoice_id→invoices, payment_profile_id→company_payment_profiles | JSON: metadata | échéancier de prélèvement technique |
| `security_alerts` | Core/Security | tenant | company_id | platform_internal | — | — | — | excluded | — | acknowledged_by→platform_users, actor_id→platform_users, company_id→companies, resolved_by→platform_users | JSON: evidence | alerte sécurité interne |
| `sessions` | Core | membre (personne) | hors FK: user_id | secret | — | — | — | excluded | — | platform_user_id→platform_users, user_id→users | — | session |
| `shipments` | logistics | tenant | company_id | personal | personal | logistics | logistics/shipments.csv | covered | assigned_employee_id | assigned_to_user_id→users, company_id→companies, created_by_user_id→users | — | — |
| `stored_files` | Core/Storage | tenant | company_id | business | — | Core/Storage | fichiers des 4 familles de documents | partially_covered | fichiers des justificatifs, dossiers disciplinaires, notes de frais, DSN, documents signés, incidents, imports de bulletins | company_id→companies | disk, path | — |
| `subscriptions` | Core/Billing | tenant | company_id | business | — | Core/Billing | billing/subscriptions | partially_covered | add-ons (company_addon_subscriptions) | company_id→companies, coupon_id→billing_coupons | JSON: metadata | — |
| `support_messages` | Core/Support | tenant | fk ticket_id→support_tickets | business | — | Core/Support | proposé : core/support/support_messages.csv | missing | — | ticket_id→support_tickets ; polymorphe: sender | JSON: attachments | — |
| `support_tickets` | Core/Support | tenant | company_id | business | — | Core/Support | proposé : core/support/support_tickets.csv | missing | — | assigned_to_platform_user_id→platform_users, closed_by_platform_user_id→platform_users, company_id→companies, created_by_user_id→users | — | — |
| `two_factor_credentials` | Core/Auth | membre (personne) | hors FK: authenticatable (membre) | secret | — | — | — | excluded | — | polymorphe: authenticatable | — | secret 2FA |
| `usage_snapshots` | Core/Usage | tenant | company_id | platform_internal | — | — | — | excluded | — | company_id→companies | — | agrégat d'usage |
| `users` | Core/Models | membre (personne) | hors FK: personne membre, via memberships.user_id | personal | personal | Core/Models | members.csv (nom, e-mail) | partially_covered | last_login_at ; jamais password / remember_token | — | JSON: email_identity | table mixte : projection sans password, remember_token |
| `webhook_deliveries` | Core/Integrations | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies, domain_event_id→domain_events, webhook_subscription_id→webhook_subscriptions | — | journal de livraison |
| `webhook_subscriptions` | Core/Integrations | tenant | company_id | business | — | Core/Integrations | proposé : core/integrations/webhook_subscriptions.csv | missing | — | company_id→companies, created_by→users | JSON: events | table mixte : projection sans secret |
| `workflow_execution_logs` | Core/Automation | tenant | company_id | technical | — | — | — | excluded | — | workflow_rule_id→workflow_rules | JSON: trigger_payload, actions_executed | journal d'exécution des règles |
| `workflow_rules` | Core/Automation | tenant | company_id | business | — | Core/Automation | proposé : core/automation/workflow_rules.csv | missing | — | company_id→companies | JSON: trigger_config, conditions, actions | — |
| `workforce_absence_documents` | workforce · Absences | tenant | company_id | sensitive | sensitive : justificatifs d'absence (santé) | workforce · Absences | proposé : absences/absence_documents.csv | missing | — | company_id→companies, employee_id→workforce_employees, leave_request_id→workforce_leave_requests, reviewed_by→users … | path | — |
| `workforce_absence_events` | workforce · Absences | tenant | company_id | sensitive | sensitive : cycle des justificatifs d'absence | workforce · Absences | proposé : absences/absence_events.csv | missing | — | actor_id→users, company_id→companies, leave_request_id→workforce_leave_requests | JSON: payload | — |
| `workforce_act_rates` | workforce · Actes | tenant | company_id | personal | confidential : rémunération / paie | workforce · Actes | proposé : actes/act_rates.csv | missing | — | act_type_id→workforce_act_types, company_id→companies, created_by→users | — | — |
| `workforce_act_records` | workforce · Actes | tenant | company_id | personal | confidential : rémunération / paie | workforce · Actes | proposé : actes/act_records.csv | missing | — | act_type_id→workforce_act_types, company_id→companies, decided_by→users, declared_by→users … | — | — |
| `workforce_act_types` | workforce · Actes | tenant | company_id | business | — | workforce · Actes | proposé : actes/act_types.csv | missing | — | company_id→companies | — | — |
| `workforce_activity_presets` | workforce · Planning | tenant | company_id | business | — | workforce · Planning | proposé : planning/activity_presets.csv | missing | — | company_id→companies | JSON: metadata | — |
| `workforce_announcement_receipts` | workforce · Annonces | tenant | company_id | personal | personal | workforce · Annonces | proposé : annonces/announcement_receipts.csv | missing | — | announcement_id→workforce_announcements, company_id→companies, employee_id→workforce_employees | — | — |
| `workforce_announcements` | workforce · Annonces | tenant | company_id | business | — | workforce · Annonces | proposé : annonces/announcements.csv | missing | — | company_id→companies, created_by→users | — | — |
| `workforce_compensation_plans` | workforce · Paie | tenant | company_id | personal | confidential : rémunération / paie | workforce · Paie | proposé : paie/compensation_plans.csv | missing | — | company_id→companies, contract_id→workforce_employment_contracts | JSON: metadata, benefits | — |
| `workforce_contract_amendments` | workforce · Actes | tenant | company_id | personal | personal | workforce · Actes | proposé : actes/contract_amendments.csv | missing | — | company_id→companies, contract_id→workforce_employment_contracts, created_by→users, employee_id→workforce_employees … | JSON: changes | — |
| `workforce_coverage_categories` | workforce · Planning | tenant | company_id | business | — | workforce · Planning | proposé : planning/coverage_categories.csv | missing | — | company_id→companies | JSON: conditions, metadata | — |
| `workforce_coverage_requirements` | workforce · Planning | tenant | company_id | business | — | workforce · Planning | proposé : planning/coverage_requirements.csv | missing | — | company_id→companies, work_location_id→workforce_work_locations | JSON: metadata | — |
| `workforce_day_declarations` | workforce · Déclarations | tenant | company_id | personal | personal | workforce · Déclarations | proposé : déclarations/day_declarations.csv | missing | — | company_id→companies, decided_by→users, declared_by→users, employee_id→workforce_employees … | — | — |
| `workforce_departments` | workforce | tenant | company_id | business | — | workforce | nom dans employees.csv | partially_covered | structure (rattachements, responsables) | company_id→companies, manager_id→workforce_employees, parent_id→workforce_departments | JSON: metadata | — |
| `workforce_discipline_case_documents` | workforce · Discipline | tenant | company_id | sensitive | sensitive : disciplinaire | workforce · Discipline | proposé : discipline/discipline_case_documents.csv | missing | — | — | path | — |
| `workforce_discipline_case_events` | workforce · Discipline | tenant | company_id | sensitive | sensitive : disciplinaire | workforce · Discipline | proposé : discipline/discipline_case_events.csv | missing | — | — | JSON: payload | — |
| `workforce_discipline_cases` | workforce · Discipline | tenant | company_id | sensitive | sensitive : disciplinaire | workforce · Discipline | proposé : discipline/discipline_cases.csv | missing | — | company_id→companies | path | — |
| `workforce_discipline_fact_events` | workforce · Actes | tenant | company_id | sensitive | sensitive : disciplinaire | workforce · Actes | proposé : actes/discipline_fact_events.csv | missing | — | — | JSON: payload | — |
| `workforce_discipline_facts` | workforce · Discipline | tenant | company_id | sensitive | sensitive : disciplinaire | workforce · Discipline | proposé : discipline/discipline_facts.csv | missing | — | company_id→companies ; polymorphe: source | — | — |
| `workforce_discipline_rules` | workforce · Discipline | tenant | company_id | sensitive | sensitive : disciplinaire | workforce · Discipline | proposé : discipline/discipline_rules.csv | missing | — | company_id→companies | JSON: natures | — |
| `workforce_discipline_sanctions` | workforce · Discipline | tenant | company_id | sensitive | sensitive : disciplinaire | workforce · Discipline | proposé : discipline/discipline_sanctions.csv | missing | — | company_id→companies | JSON: regulatory | — |
| `workforce_discipline_settings` | workforce · Discipline | tenant | company_id | sensitive | sensitive : disciplinaire | workforce · Discipline | proposé : discipline/discipline_settings.csv | missing | — | company_id→companies | JSON: scale | — |
| `workforce_dsn_declarations` | workforce · Paie | tenant | company_id | personal | confidential : rémunération / paie | workforce · Paie | proposé : paie/dsn_declarations.csv | missing | — | company_id→companies, payroll_run_id→workforce_payroll_runs | file_path, technical_receipt_path, business_report_path ; JSON: validation_errors, payload_snapshot, gateway_metadata | — |
| `workforce_dsn_submission_locks` | workforce · Paie | tenant | fk declaration_id→workforce_dsn_declarations | technical | — | — | — | excluded | — | declaration_id→workforce_dsn_declarations | — | verrou |
| `workforce_employee_functions` | workforce | tenant | company_id | personal | personal | workforce | proposé : workforce/employee_functions.csv | missing | — | company_id→companies, created_by→users, employee_id→workforce_employees, job_role_id→workforce_job_roles | JSON: history | — |
| `workforce_employee_tax_profiles` | workforce · Paie | tenant | company_id | sensitive | sensitive : fiscalité / NIR | workforce · Paie | proposé : paie/employee_tax_profiles.csv | missing | — | company_id→companies, employee_id→workforce_employees | JSON: metadata | — |
| `workforce_employees` | workforce | tenant | company_id | personal | personal | workforce | workforce/employees.csv | partially_covered | user_id (lien membre), worker_status, manager_id, metadata, champs personnalisés (field_values) | company_id→companies, department_id→workforce_departments, job_role_id→workforce_job_roles, manager_id→workforce_employees … | JSON: metadata | — |
| `workforce_employment_contracts` | workforce | tenant | company_id | personal | personal | workforce | workforce/contracts.csv | partially_covered | convention, établissement, catégorie / coefficient, forfait (jours/heures), période d'essai, work_model_key, time_basis ; avenants (workforce_contract_amendments) | category_ref_id→convention_categories, company_id→companies, convention_collective_id→convention_collectives, employee_id→workforce_employees … | JSON: custom_compliance_rules, metadata | — |
| `workforce_establishments` | workforce | tenant | company_id | business | — | workforce | proposé : workforce/establishments.csv | missing | — | company_id→companies, convention_collective_id→convention_collectives | — | — |
| `workforce_exit_documents` | workforce · Sorties | tenant | company_id | personal | personal | workforce · Sorties | proposé : sorties/exit_documents.csv | missing | — | company_id→companies | JSON: corrections, versions, handover, payment_confirmation … | — |
| `workforce_exit_settlement_items` | workforce · Sorties | tenant | company_id | personal | confidential : rémunération / paie | workforce · Sorties | proposé : sorties/exit_settlement_items.csv | missing | — | company_id→companies | JSON: origin, justification, missing, history | — |
| `workforce_exit_settlements` | workforce · Sorties | tenant | company_id | personal | confidential : rémunération / paie | workforce · Sorties | proposé : sorties/exit_settlements.csv | missing | — | company_id→companies | JSON: inputs | — |
| `workforce_expenses` | workforce · Notes de frais | tenant | company_id | personal | personal | workforce · Notes de frais | proposé : notes-de-frais/expenses.csv | missing | — | company_id→companies, decided_by→users, employee_id→workforce_employees | receipt_path | — |
| `workforce_favorites` | workforce | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies, user_id→users ; polymorphe: favoritable | — | préférence d'affichage |
| `workforce_job_roles` | workforce | tenant | company_id | business | — | workforce | nom dans employees.csv | partially_covered | référentiel des postes | company_id→companies, department_id→workforce_departments | JSON: metadata | — |
| `workforce_leave_balances` | workforce · Congés | tenant | company_id | derived_recomputable | personal | workforce · Congés | proposé : congés/leave_balances.csv | missing | — | company_id→companies, employee_id→workforce_employees, leave_type_id→workforce_leave_types | — | cache des soldes : exclure le cache, mais restituer un solde par personne et par type calculé depuis le grand livre (valeur métier) |
| `workforce_leave_ledger_entries` | workforce · Congés | tenant | company_id | personal | personal | workforce · Congés | proposé : congés/leave_ledger_entries.csv | missing | — | company_id→companies, employee_id→workforce_employees, leave_type_id→workforce_leave_types ; polymorphe: reference, actor | JSON: metadata | — |
| `workforce_leave_requests` | workforce · Congés | tenant | company_id | sensitive | sensitive : motif et arrêt maladie (stoppage) — colonnes sensibles | workforce · Congés | time/leaves | partially_covered | type de congé (nom), autorisation / justificatif (statuts, échéances), arrêt (stoppage), prolongation | company_id→companies, employee_id→workforce_employees, leave_type_id→workforce_leave_types, reviewer_id→users | JSON: metadata, stoppage | — |
| `workforce_leave_types` | workforce · Congés | tenant | company_id | personal | personal | workforce · Congés | proposé : congés/leave_types.csv | missing | — | company_id→companies | JSON: metadata, durations, declarable_by, validated_by | — |
| `workforce_onboardings` | workforce · Arrivées | tenant | company_id | personal | personal | workforce · Arrivées | proposé : arrivées/onboardings.csv | missing | — | — | JSON: completed_steps, deferred_steps, applied_summary | — |
| `workforce_payroll_calculations` | workforce · Paie | tenant | company_id | personal | confidential : rémunération / paie | workforce · Paie | proposé : paie/payroll_calculations.csv | missing | — | company_id→companies, payroll_line_id→workforce_payroll_lines | JSON: contribution_lines, tax_breakdown, benefit_lines, deduction_lines … | — |
| `workforce_payroll_lines` | workforce · Paie | tenant | company_id | personal | confidential : rémunération / paie | workforce · Paie | proposé : paie/payroll_lines.csv | missing | — | company_id→companies, employee_id→workforce_employees, payroll_run_id→workforce_payroll_runs, timesheet_period_id→workforce_timesheet_periods | JSON: gross_breakdown, compensation_snapshot, timesheet_snapshot, export_payload … | — |
| `workforce_payroll_runs` | workforce · Paie | tenant | company_id | personal | confidential : rémunération / paie | workforce · Paie | proposé : paie/payroll_runs.csv | missing | — | company_id→companies, computed_by→users, exported_by→users, validated_by→users | export_path ; JSON: anomalies, exported_snapshot, policy_snapshot, metadata | — |
| `workforce_payroll_ytd_snapshots` | workforce · Paie | tenant | company_id | derived_recomputable | confidential : rémunération / paie | workforce · Paie | proposé : paie/payroll_ytd_snapshots.csv | missing | — | company_id→companies, employee_id→workforce_employees, payroll_calculation_id→workforce_payroll_calculations | JSON: ytd_contribution_lines, months_included, rule_versions_used | cumuls annuels de paie : recalculables, mais utiles hors Leezr → export conseillé |
| `workforce_planning_notification_outbox` | workforce · Planning | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | JSON: groups | outbox |
| `workforce_planning_operations` | workforce · Planning | tenant | company_id | business | — | workforce · Planning | proposé : planning/planning_operations.csv | missing | — | company_id→companies, user_id→users | JSON: created_shift_ids, move_payload, intent | — |
| `workforce_presence_detection_states` | workforce · Présence | tenant | company_id | technical | — | — | — | excluded | — | company_id→companies | — | état de détection |
| `workforce_presence_incident_events` | workforce · Présence | tenant | company_id | personal | personal | workforce · Présence | proposé : présence/presence_incident_events.csv | missing | — | company_id→companies | JSON: payload | — |
| `workforce_presence_incidents` | workforce · Présence | tenant | company_id | personal | personal | workforce · Présence | proposé : présence/presence_incidents.csv | missing | — | company_id→companies | JSON: policy_snapshot, justification_document | — |
| `workforce_referral_settings` | workforce · Cooptation | tenant | company_id | business | — | workforce · Cooptation | proposé : cooptation/referral_settings.csv | missing | — | company_id→companies | JSON: job_role_ids | — |
| `workforce_referrals` | workforce · Cooptation | tenant | company_id | personal | personal | workforce · Cooptation | proposé : cooptation/referrals.csv | missing | — | company_id→companies, job_role_id→workforce_job_roles | — | table mixte : projection sans token_hash |
| `workforce_request_escalations` | workforce · Demandes | tenant | company_id | personal | personal | workforce · Demandes | proposé : demandes/request_escalations.csv | missing | — | company_id→companies ; polymorphe: request | — | — |
| `workforce_schedule_templates` | workforce · Planning | tenant | company_id | business | — | workforce · Planning | proposé : planning/schedule_templates.csv | missing | — | company_id→companies, work_location_id→workforce_work_locations | JSON: metadata | — |
| `workforce_scheduled_activities` | workforce · Planning | tenant | company_id | personal | personal | workforce · Planning | proposé : planning/scheduled_activities.csv | missing | — | company_id→companies, schedule_template_id→workforce_schedule_templates, shift_id→workforce_shifts, work_location_id→workforce_work_locations ; polymorphe: subject | JSON: metadata | — |
| `workforce_shift_swaps` | workforce · Planning | tenant | company_id | personal | personal | workforce · Planning | proposé : planning/shift_swaps.csv | missing | — | company_id→companies, decided_by→users, requester_employee_id→workforce_employees, shift_id→workforce_shifts … | — | — |
| `workforce_shifts` | workforce · Planning | tenant | company_id | personal | personal | workforce · Planning | time/planning | partially_covered | lieu, poste, statut d'annulation et motif | company_id→companies, employee_id→workforce_employees, replaces_shift_id→workforce_shifts, schedule_template_id→workforce_schedule_templates … | JSON: template_snapshot, metadata | — |
| `workforce_signature_certificates` | workforce · Signature | tenant | company_id | personal | personal | workforce · Signature | proposé : signature/signature_certificates.csv | missing | — | company_id→companies, signature_request_id→workforce_signature_requests, signature_signer_id→workforce_signature_signers | JSON: metadata | table mixte : projection sans clé privée / matériel de certificat |
| `workforce_signature_enrollments` | workforce · Signature | tenant | company_id | personal | personal | workforce · Signature | proposé : signature/signature_enrollments.csv | missing | — | company_id→companies, signature_signer_id→workforce_signature_signers | — | — |
| `workforce_signature_events` | workforce · Signature | tenant | company_id | personal | personal | workforce · Signature | proposé : signature/signature_events.csv | missing | — | company_id→companies, signature_request_id→workforce_signature_requests, signature_signer_id→workforce_signature_signers ; polymorphe: actor | JSON: payload | — |
| `workforce_signature_requests` | workforce · Signature | tenant | company_id | personal | personal | workforce · Signature | proposé : signature/signature_requests.csv | missing | — | company_id→companies, generated_document_id→generated_documents, initiator_id→users ; polymorphe: subject | signed_document_path ; JSON: metadata | — |
| `workforce_signature_settings` | workforce · Signature | tenant | company_id | personal | personal | workforce · Signature | proposé : signature/signature_settings.csv | missing | — | company_id→companies | JSON: metadata | — |
| `workforce_signature_signers` | workforce · Signature | tenant | company_id | personal | personal | workforce · Signature | proposé : signature/signature_signers.csv | missing | — | company_id→companies, signature_request_id→workforce_signature_requests ; polymorphe: party | JSON: metadata, signing_prep | table mixte : projection sans token_hash, token_*, signing_prep* |
| `workforce_time_entries` | workforce · Temps | tenant | company_id | personal | personal | workforce · Temps | time/entries + time/breaks (annuel) | covered | positions (géolocalisation) volontairement hors | company_id→companies, employee_id→workforce_employees | JSON: metadata | — |
| `workforce_time_entry_breaks` | workforce · Temps | tenant | company_id | personal | personal | workforce · Temps | time/breaks | covered | — | company_id→companies, time_entry_id→workforce_time_entries | — | — |
| `workforce_time_entry_positions` | workforce · Temps | tenant | company_id | sensitive | sensitive : géolocalisation | workforce · Temps | proposé : temps/time_entry_positions.csv | missing | — | company_id→companies, time_entry_id→workforce_time_entries, work_location_id→workforce_work_locations | — | — |
| `workforce_time_policies` | workforce · Temps | tenant | company_id | business | — | workforce · Temps | proposé : temps/time_policies.csv | missing | — | company_id→companies | JSON: channels, presence_rules | — |
| `workforce_time_policy_assignments` | workforce · Temps | tenant | company_id | business | — | workforce · Temps | proposé : temps/time_policy_assignments.csv | missing | — | company_id→companies, created_by→users, policy_id→workforce_time_policies | — | — |
| `workforce_time_regularizations` | workforce · Temps | tenant | company_id | personal | personal | workforce · Temps | proposé : temps/time_regularizations.csv | missing | — | company_id→companies, created_by→users, employee_id→workforce_employees, payroll_run_id→workforce_payroll_runs … | — | — |
| `workforce_timesheet_lines` | workforce · Temps | tenant | company_id | derived_recomputable | personal | workforce · Temps | time/daily | covered | anomalies (JSON) | company_id→companies, employee_id→workforce_employees, timesheet_period_id→workforce_timesheet_periods | JSON: anomalies, source_snapshot, metadata | jour calculé depuis les pointages, déjà exporté (valeur métier) |
| `workforce_timesheet_periods` | workforce · Temps | tenant | company_id | business | — | workforce · Temps | proposé : temps/timesheet_periods.csv | missing | — | approved_by→users, company_id→companies, employee_id→workforce_employees, locked_by→users … | JSON: policy_snapshot, metadata | — |
| `workforce_week_template_lines` | workforce · Planning | tenant | company_id | business | — | workforce · Planning | proposé : planning/week_template_lines.csv | missing | — | company_id→companies, week_template_id→workforce_week_templates | JSON: metadata | — |
| `workforce_week_templates` | workforce · Planning | tenant | company_id | business | — | workforce · Planning | proposé : planning/week_templates.csv | missing | — | company_id→companies | JSON: metadata | — |
| `workforce_work_incident_documents` | workforce · Incidents | tenant | company_id | sensitive | sensitive : accident / incident du travail (santé) | workforce · Incidents | proposé : incidents/work_incident_documents.csv | missing | — | — | path | — |
| `workforce_work_incident_events` | workforce · Incidents | tenant | company_id | sensitive | sensitive : accident / incident du travail (santé) | workforce · Incidents | proposé : incidents/work_incident_events.csv | missing | — | — | JSON: payload | — |
| `workforce_work_incidents` | workforce · Incidents | tenant | company_id | sensitive | sensitive : accident / incident du travail (santé) | workforce · Incidents | proposé : incidents/work_incidents.csv | missing | — | company_id→companies | JSON: witnesses | — |
| `workforce_work_locations` | workforce · Lieux | tenant | company_id | business | — | workforce · Lieux | proposé : lieux/work_locations.csv | missing | — | company_id→companies, establishment_id→workforce_establishments | JSON: metadata | table mixte : projection sans qr_secret |
| `workforce_workload_reviews` | workforce · Charge | tenant | company_id | personal | personal | workforce · Charge | proposé : charge/workload_reviews.csv | missing | — | company_id→companies, employee_id→workforce_employees, reviewer_id→users | — | — |

## 11. Tables Platform et globales (hors archive d'entreprise)

Données Platform, catalogues, référentiels publics, files et caches techniques, sans rattachement à une entreprise. Exclues des archives Company, sauf les **référentiels nécessaires à l'interprétation** listés en §10 (`shared_reference`).

`audience_tokens`, `automation_rules`, `automation_run_logs`, `billing_coupons`, `billing_job_heartbeats`, `billing_vat_checks`, `billing_webhook_dead_letters`, `cache`, `cache_locks`, `convention_articles`, `convention_categories`, `convention_changes`, `convention_collective_rules`, `convention_extractions`, `convention_preset_snapshots`, `convention_sync_runs`, `convention_versions`, `documentation_articles`, `documentation_feedbacks`, `documentation_groups`, `documentation_search_logs`, `documentation_topics`, `email_contacts`, `email_orchestration_rules`, `email_templates`, `failed_jobs`, `feature_flags`, `fx_rates`, `job_batches`, `jobdomain_convention_associations`, `jobdomain_dashboard_defaults`, `jobdomain_market_overlays`, `jobdomain_preset_links`, `jobs`, `languages`, `mailing_list_subscriptions`, `mailing_lists`, `market_language`, `market_public_holidays`, `market_rule_proposals`, `market_rule_sets`, `market_subdivisions`, `migrations`, `organization_presets`, `platform_ai_modules`, `platform_audit_logs`, `platform_billing_policies`, `platform_font_families`, `platform_fonts`, `platform_modules`, `platform_notification_preferences`, `platform_password_reset_tokens`, `platform_payment_method_rules`, `platform_payment_modules`, `platform_permissions`, `platform_role_permission`, `platform_role_user`, `platform_roles`, `platform_settings`, `platform_user_dashboard_layouts`, `platform_users`, `presets`, `scheduled_task_runs`, `scheduled_task_states`, `scheduler_heartbeats`, `signature_webhook_events`, `storage_reconcile_runs`, `subscribers`, `system_sync_baselines`, `translation_bundles`, `translation_overrides`, `webhook_events`
