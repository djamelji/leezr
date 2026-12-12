import json, collections
# P1-0 (docs/bmad/p1-0-inventaire-donnees-tenant.md) — usage : php scripts/data-extract/p1-0-facts.php facts.json && python3 scripts/data-extract/p1-0-render.py facts.json out.md
d=json.load(open(''+__import__('sys').argv[1]+''))

# ── tables outside company_id/FK that still carry tenant data (found by reading columns, P1-0 §1.3)
EXTRA_TENANT={'companies':'racine du tenant','users':'personne membre, via memberships.user_id','email_attachments':'email_log_id→email_logs (sans FK)',
 'notification_preferences':'user_id (préférence du membre)','two_factor_credentials':'authenticatable (membre)','personal_access_tokens':'tokenable (membre)',
 'sessions':'user_id','password_reset_tokens':'email du membre'}
for t,v in EXTRA_TENANT.items():
    if t in d: d[t]['tenant']=d[t]['tenant'] or 'hors FK: '+v

# ── current export (CompanyDataExportBuilder) : coverage + missing business columns
COVER={
 'companies':('partially_covered','company.json','convention (default_convention_collective_id, convention_*), org_profile_key, week_start_day, address_insee_code — exclues (décision commerciale Platform, pas une donnée de la société) : deferred_payment_allowed, deferred_payment_override, deferred_max_outstanding_cents, financial_freeze, suspension_reason'),
 'memberships':('partially_covered','members.csv','company_role_id (rôle détaillé via company_roles), invitations (statut/dates), suspension_reason'),
 'users':('partially_covered','members.csv (nom, e-mail)','last_login_at ; jamais password / remember_token'),
 'workforce_employees':('partially_covered','workforce/employees.csv','user_id (lien membre), worker_status, manager_id, metadata, champs personnalisés (field_values)'),
 'workforce_employment_contracts':('partially_covered','workforce/contracts.csv','convention, établissement, catégorie / coefficient, forfait (jours/heures), période d\'essai, work_model_key, time_basis ; avenants (workforce_contract_amendments)'),
 'workforce_time_entries':('covered','time/entries + time/breaks (annuel)','positions (géolocalisation) volontairement hors'),
 'workforce_time_entry_breaks':('covered','time/breaks',''),
 'workforce_timesheet_lines':('covered','time/daily','anomalies (JSON)'),
 'workforce_shifts':('partially_covered','time/planning','lieu, poste, statut d\'annulation et motif'),
 'workforce_leave_requests':('partially_covered','time/leaves','type de congé (nom), autorisation / justificatif (statuts, échéances), arrêt (stoppage), prolongation'),
 'shipments':('covered','logistics/shipments.csv','assigned_employee_id'),
 'invoices':('partially_covered','billing/invoices','lignes (invoice_lines), avoirs, paiements, remboursements, taxe et exonération'),
 'subscriptions':('partially_covered','billing/subscriptions','add-ons (company_addon_subscriptions)'),
 'company_audit_logs':('covered','audit/company_audit_log.csv','ip_address / user_agent exclus volontairement (manifeste)'),
 'member_documents':('covered','documents/personnel + index',''),'company_documents':('covered','documents/company + index',''),
 'generated_documents':('covered','documents/generated + index',''),'published_payslips':('covered','documents/payslips + index',''),
 'stored_files':('partially_covered','fichiers des 4 familles de documents','fichiers des justificatifs, dossiers disciplinaires, notes de frais, DSN, documents signés, incidents, imports de bulletins'),
 'workforce_departments':('partially_covered','nom dans employees.csv','structure (rattachements, responsables)'),
 'workforce_job_roles':('partially_covered','nom dans employees.csv','référentiel des postes'),
}

# ── nature / sensitivity / exclusion knowledge
SECRET={'api_tokens':'jeton d\'API (hash)','two_factor_credentials':'secret 2FA','personal_access_tokens':'jeton','password_reset_tokens':'jeton de réinitialisation','sessions':'session',
 'api_idempotency_keys':'clé technique d\'API','audience_tokens':'jeton de désinscription'}
MIXED={ # table métier ou de configuration avec colonnes secrètes : projection explicite
 'integration_connections':'credentials','webhook_subscriptions':'secret','api_clients':'clés / hashes','workforce_work_locations':'qr_secret',
 'workforce_signature_signers':'token_hash, token_*, signing_prep*','onboarding_invitations':'token_hash, code_hash','workforce_referrals':'token_hash',
 'company_payment_customers':'identifiants prestataire','company_payment_profiles':'jetons de moyen de paiement','users':'password, remember_token','workforce_signature_certificates':'clé privée / matériel de certificat'}
TECH={'domain_events':'outbox d\'événements','event_consumptions':'consommation d\'événements','workforce_planning_notification_outbox':'outbox','integration_inbound_events':'file entrante',
 'integration_sync_items':'file de synchronisation','integration_sync_runs':'exécutions de synchronisation','integration_sync_conflicts':'conflits de synchronisation (résolus dans les données)',
 'webhook_deliveries':'journal de livraison','api_request_logs':'journal technique d\'API','email_logs':'journal d\'envoi (contenu = notifications)','email_attachments':'pièces des e-mails envoyés',
 'workforce_dsn_submission_locks':'verrou','module_automation_states':'état de reprise P0','company_modules':'cache d\'activation (ModuleGate fait foi)',
 'company_module_activation_reasons':'raisons d\'activation','company_module_setups':'état d\'installation','company_data_exports':'les exports eux-mêmes','billing_expected_confirmations':'attente de confirmation de paiement',
 'scheduled_debits':'échéancier de prélèvement technique','billing_runs':'exécutions','company_event_sequences':'séquence technique','company_sequences':'compteur de numérotation',
 'onboarding_sessions':'session d\'accueil','company_preset_snapshots':'instantané technique','preset_applications':'trace d\'application de preset','organization_preset_applications':'trace d\'application de preset',
 'workflow_execution_logs':'journal d\'exécution des règles','ai_request_logs':'journal technique IA','ai_tool_calls':'journal technique IA','registration_funnel_events':'mesure d\'inscription',
 'company_dashboard_layouts':'préférence d\'affichage','company_dashboard_widget_suggestions':'suggestion calculée','workforce_favorites':'préférence d\'affichage',
 'workforce_presence_detection_states':'état de détection','company_storage_usage':'compteur de stockage','notification_preferences':'préférence du membre'}
PLATFORM={'platform_alerts':'alerte Platform','platform_company_creations':'trace de création Platform','security_alerts':'alerte sécurité interne','billable_events':'événements facturables internes',
 'billing_checkout_sessions':'session de paiement','billing_coupon_usages':'usage de coupon commercial','billing_spend_intents':'intention de paiement','plan_change_intents':'intention commerciale',
 'payslip_quota_usage':'quota commercial','financial_ledger_entries':'comptabilité Platform','financial_periods':'comptabilité Platform','financial_snapshots':'agrégat Platform',
 'usage_snapshots':'agrégat d\'usage','billing_invoice_line_analytics':'analytique Platform','billing_covered_intervals':'dérivé de facturation','billing_watermarks':'curseur de facturation'}
DERIVED_VALUE={'workforce_leave_balances':'cache des soldes : exclure le cache, mais restituer un solde par personne et par type calculé depuis le grand livre (valeur métier)',
 'workforce_payroll_ytd_snapshots':'cumuls annuels de paie : recalculables, mais utiles hors Leezr → export conseillé',
 'workforce_timesheet_lines':'jour calculé depuis les pointages, déjà exporté (valeur métier)'}
SHARED={'company_permissions':'référentiel des permissions (interpréter les rôles)','company_role_permission':'pivot rôle ↔ permission','jobdomains':'référentiel métier (clé)',
 'markets':'référentiel Market (clé)','legal_statuses':'référentiel des statuts juridiques','convention_collectives':'référentiel des conventions (IDCC, libellé)','plans':'catalogue des plans','notification_topics':'référentiel des sujets'}
SENSITIVE={'workforce_discipline':'disciplinaire','workforce_work_incident':'accident / incident du travail (santé)','workforce_absence_documents':'justificatifs d\'absence (santé)',
 'workforce_absence_events':'cycle des justificatifs d\'absence','workforce_time_entry_positions':'géolocalisation','workforce_employee_tax_profiles':'fiscalité / NIR',
 'workforce_leave_requests':'motif et arrêt maladie (stoppage) — colonnes sensibles','field_values':'selon le champ (person_field_disclosures)'}
CONFIDENTIAL=('workforce_payroll','workforce_compensation_plans','published_payslips','workforce_exit_settlement','payslip_import','workforce_dsn_declarations','workforce_act_records','workforce_act_rates')
PERSONAL=('workforce_employees','workforce_employment_contracts','memberships','users','workforce_time_entries','workforce_time_entry_breaks','workforce_timesheet_lines','workforce_shifts',
 'workforce_leave_','workforce_expenses','workforce_day_declarations','workforce_onboardings','workforce_referrals','workforce_signature_','field_value_changes','person_field_disclosures',
 'member_documents','onboarding_','workforce_contract_amendments','workforce_employee_functions','workforce_exit_','workforce_announcement_receipts','workforce_shift_swaps',
 'workforce_request_escalations','workforce_presence_incident','workforce_time_regularizations','workforce_workload_reviews','workforce_scheduled_activities','shipments','document_requests','document_campaign_recipients')

def owner_module(t,r):
    m=r['module'] or ''
    if t.startswith('workforce_') or t=='leave_accrual_regularisations': 
        sub={'leave':'Congés','absence':'Absences','time_':'Temps','timesheet':'Temps','shift':'Planning','schedule':'Planning','week_template':'Planning','coverage':'Planning','planning':'Planning','scheduled_activit':'Planning','activity_preset':'Planning',
             'payroll':'Paie','compensation':'Paie','dsn':'Paie','tax_profile':'Paie','act_':'Actes','discipline':'Discipline','signature':'Signature','exit':'Sorties','presence':'Présence','work_incident':'Incidents',
             'expense':'Notes de frais','referral':'Cooptation','announcement':'Annonces','onboarding':'Arrivées','request_escalation':'Demandes','day_declaration':'Déclarations','workload':'Charge','work_location':'Lieux'}
        for k,v in sub.items():
            if k in t: return 'workforce · '+v
        return 'workforce'
    if t.startswith(('invoice','payment','credit_note','company_wallet','company_addon','subscriptions','billing_','scheduled_debits','plan_change','company_payment')): return 'Core/Billing'
    if 'document' in t or t in ('requirements','stored_files'): return 'documents' if 'document' in t else ('Core/Storage' if t=='stored_files' else 'documents')
    if t.startswith('shipments'): return 'logistics'
    if t.startswith('ai_'): return 'assistant (IA)'
    if t.startswith(('integration_','api_','webhook_')): return 'Core/Integrations'
    if t.startswith(('field_','person_field')): return 'Core/Fields'
    if t.startswith('payslip_import'): return 'workforce · Paie (import)'
    if t.startswith(('convention','company_convention')): return 'Core/Conventions'
    if m: return m
    return 'Core'

def classify(t,r):
    att=r['tenant']
    scope='tenant' if att else 'platform/global'
    if t in ('users','sessions','password_reset_tokens','two_factor_credentials','personal_access_tokens','notification_preferences'): scope='membre (personne)'
    sens='—'
    for k,v in SENSITIVE.items():
        if t.startswith(k) or t==k: sens='sensitive : '+v
    if sens=='—' and t.startswith(CONFIDENTIAL): sens='confidential : rémunération / paie'
    if sens=='—' and (t.startswith(PERSONAL)): sens='personal'
    cov,ds,miss=COVER.get(t,(None,'',''))
    why=''
    if t in SECRET: nature,cov,why='secret','excluded',SECRET[t]
    elif t in PLATFORM: nature,cov,why='platform_internal','excluded',PLATFORM[t]
    elif t in TECH: nature,cov,why='technical','excluded',TECH[t]
    elif t in DERIVED_VALUE: nature='derived_recomputable'; cov=cov or 'missing'; why=DERIVED_VALUE[t]
    elif t in SHARED: nature,cov,why='shared_reference','missing' if not att else 'missing',SHARED[t]
    elif not att: nature,cov,why=('platform_internal','excluded','donnée Platform / globale, sans rattachement à une entreprise')
    else:
        nature='sensitive' if sens.startswith('sensitive') else 'personal' if sens in ('personal',) or sens.startswith('confidential') else 'business'
        cov=cov or 'missing'
    if t in MIXED: why=(why+' ; ' if why else '')+'table mixte : projection sans '+MIXED[t]
    prov=owner_module(t,r) if att and nature not in ('technical','platform_internal','secret') else '—'
    if not ds and prov!='—' and cov!='excluded': ds='proposé : '+prov.split(' · ')[-1].lower().replace(' ','-')+'/'+t.replace('workforce_','')+'.csv'
    rel=', '.join(r['fks'][:4])+(' …' if len(r['fks'])>4 else '')
    if r['poly']: rel=(rel+' ; ' if rel else '')+'polymorphe: '+', '.join(r['poly'])
    files=', '.join(r['files']) if r['files'] else ''
    if r['json']: files=(files+' ; ' if files else '')+'JSON: '+', '.join(r['json'][:4])+(' …' if len(r['json'])>4 else '')
    return dict(t=t,module=owner_module(t,r) if (att or t in SHARED) else (r['module'] or '—'),scope=scope,att=att or '—',nature=nature,sens=sens,prov=prov,ds=ds,cov=cov,miss=miss,rel=rel or '—',files=files or '—',why=why or '—')

rows=[classify(t,r) for t,r in sorted(d.items())]
ten=[x for x in rows if x['scope']!='platform/global' or x['nature']=='shared_reference']
glob=[x for x in rows if x not in ten]
C=collections.Counter
nat=C(x['nature'] for x in ten); cov=C(x['cov'] for x in ten)
L=[]
L+=["# P1-0 — Cartographie des données tenant et couverture de l'export (lecture seule)","",
"> 2026-12-12 · DEV local (`leezr`, migrations à jour) · **aucun code, aucun changement du contenu exporté**. Mesure reproductible (`scripts/data-extract/p1-0-facts.php` puis `p1-0-render.py`) : `information_schema` (colonnes, clés étrangères en chaîne), modèles Eloquent (`getTable()`, `morphTo`, `BelongsToCompany`) et lecture des colonnes des tables sans clé étrangère. Classification **proposée** pour revue (ChatGPT, puis propriétaire pour la politique des données sensibles).","",
"## 1. Méthode et périmètre","",
f"- {len(d)} tables. **{sum(1 for r in d.values() if r['tenant'])} rattachées à une entreprise** : 175 par `company_id`, 14 par clé étrangère en chaîne, et {len(EXTRA_TENANT)} **hors clé étrangère** trouvées à la lecture des colonnes (`companies` = racine ; `users`, `sessions`, jetons et préférences = le **membre** ; `email_attachments` via `email_log_id` sans contrainte).",
"- 34 tables ont des relations **polymorphes** (`*_type` / `*_id`) : elles sont listées par table (colonne Relations) ; un fournisseur doit résoudre la cible et ne jamais exporter une cible d'une autre entreprise.",
"- Les fichiers sont référencés de deux façons : registre `stored_files` (ADR-963) **et** colonnes de chemin propres à 16 tables (`file_path`, `path`, `receipt_path`, `signed_document_path`…). Les deux sont listés.",
f"- {sum(len(r['json']) for r in d.values() if r['tenant'])} colonnes JSON dans le périmètre : exportées **avec la ligne** qui les porte (sérialisées), jamais seules ; leurs clés doivent être documentées par le fournisseur (P1b).",
"- 0 suppression logique (`deleted_at`) dans le périmètre tenant : l'historique est conservé par statuts (annulé, résilié, remplacé), à exporter tel quel.",
"- Hors mesure : les tables du chantier Device Manager / Live Cockpit (Claude Code 2) n'existent pas encore dans ce schéma ; elles entreront dans l'invariant de couverture avec eux.","",
"## 2. Les deux axes (validés par ChatGPT)","",
"- **Nature** : business · personal · sensitive · derived_recomputable · technical · secret · platform_internal · shared_reference. La **sensibilité** est portée à part (sensitive : santé, disciplinaire, géolocalisation, NIR / fiscalité ; confidential : rémunération et paie ; personal).",
"- **Couverture** : covered · partially_covered · missing · excluded · unclassified. Une table classée n'est pas pour autant couverte.","",
"## 3. Mesure de couverture de l'export historique","","| Couverture | Tables tenant |","|---|---|"]+[f"| {k} | {v} |" for k,v in cov.most_common()]+["","| Nature | Tables tenant |","|---|---|"]+[f"| {k} | {v} |" for k,v in nat.most_common()]+["",
f"**Constat** : sur {len(ten)} structures tenant (et référentiels nécessaires), l'export complet actuel en couvre **{cov['covered']} entièrement et {cov['partially_covered']} partiellement** ; **{cov['missing']} sont absentes** alors qu'elles relèvent légitimement de l'entreprise. Le ZIP « complet » n'est donc pas exhaustif : P1c devra l'indiquer explicitement dans le manifeste.","",
"## 4. Matrice des fournisseurs par module (proposée)",""]
by=collections.defaultdict(lambda: collections.Counter())
for x in ten:
    if x['prov']!='—': by[x['prov']][x['cov']]+=1
L+=["| Module fournisseur | covered | partially | missing |","|---|---|---|---|"]+[f"| {m} | {c['covered']} | {c['partially_covered']} | {c['missing']} |" for m,c in sorted(by.items())]
L+=["","Le Core ne porte que l'orchestrateur et ses propres données (entreprise, membres, rôles, audit, fichiers, facturation de l'entreprise) ; chaque module porte son fournisseur (contrat ADR P1).","",
"## 5. Données sensibles et confidentielles","",]+[f"- `{x['t']}` — {x['sens']}" for x in ten if x['sens'].startswith(('sensitive','confidential'))]+["",
"Politique **proposée** (recommandation ChatGPT, **décision du propriétaire**) : hors de l'export standard ; inclusion explicite, permission métier et réauthentification ; jamais un accès implicite du seul fait d'être propriétaire ; le manifeste dit ce qui est inclus, exclu ou inaccessible.","",
"## 6. Exclusions motivées","",]+[f"- `{x['t']}` ({x['nature']}) — {x['why']}" for x in ten if x['cov']=='excluded']+["",
"**Tables mixtes** (jamais exclues entières : projection explicite des colonnes autorisées, jamais `SELECT *`) :",""]+[f"- `{t}` — sans {c}" for t,c in MIXED.items()]+["",
"## 7. Données dérivées","",]+[f"- `{t}` — {w}" for t,w in DERIVED_VALUE.items()]+["- Règle : un agrégat ne remplace jamais la source historique (le grand livre des congés est exporté, le solde en est une restitution).","",
"## 8. Datasets manquants proposés (pour P1b, après revue)","",
"- **workforce · Congés** : types de congés, grand livre (source des soldes), soldes restitués, régularisations (ADR-965.3).",
"- **workforce · Absences / Incidents / Discipline** (sensibles) : absences et leurs justificatifs (fichiers), incidents du travail, faits / dossiers / sanctions disciplinaires (fichiers).",
"- **workforce · Paie / Actes / Sorties** (confidentiels) : exécutions et lignes de paie, cumuls, plans de rémunération, DSN (fichiers et accusés), actes et tarifs, soldes de tout compte.",
"- **workforce · Signature** : demandes, signataires (sans jetons), événements, documents signés (fichiers).",
"- **workforce · Planning / Temps** : modèles, semaines types, besoins de couverture, échanges de postes, régularisations de temps, périodes de feuilles de temps, politiques de temps.",
"- **workforce · autres** : notes de frais (justificatifs), déclarations de journée, arrivées, cooptation, annonces et accusés de lecture, établissements, fonctions, avenants.",
"- **Core / Billing de l'entreprise** : lignes de facture, avoirs, paiements, remboursements, portefeuille et mouvements, abonnements aux add-ons.",
"- **Core / Fields / Rôles / Documents** : définitions et valeurs des champs personnalisés (et historique), rôles et permissions, types / modèles / versions / demandes / campagnes de documents, exigences.",
"- **Assistant IA** : réglages, brouillons, consignes permanentes (à trancher : utile à l'entreprise ou technique).","",
"## 9. Risques et cas particuliers","",
"- **Polymorphes** : une cible d'une autre entreprise ne doit jamais être résolue (test d'isolement à deux entreprises, P1a).",
"- **Champs personnalisés** : `person_field_disclosures` décide qui voit quoi ; l'export doit respecter la même règle que l'écran.",
"- **Membres partagés** : un utilisateur peut appartenir à plusieurs entreprises ; seul le lien de **cette** entreprise est exporté.",
"- **Fichiers volumineux** : la limite actuelle consigne `over_size_budget` ; P1c découpera en volumes, jamais de troncature silencieuse.",
"- **Cohérence temporelle** : les jeux sont lus à des instants différents ; le manifeste donnera l'heure de lecture de chacun, sans prétendre à un instantané transactionnel.",
"- **À trancher** : `notification_events` (historique utile ?), `support_tickets` / `support_messages` (export côté entreprise ?), `integration_external_ids` (utile à une migration), `ai_*` (réglages et brouillons).","",
"## 10. Cartographie table par table (périmètre tenant et référentiels)","",
"| Table | Module | Portée | Rattachement | Nature | Sensibilité | Fournisseur | Dataset | Couverture | Colonnes métier manquantes | Relations | Fichiers / JSON | Exclusion / remarque |","|"+"---|"*13]
for x in ten:
    L.append("| `{t}` | {module} | {scope} | {att} | {nature} | {sens} | {prov} | {ds} | {cov} | {miss} | {rel} | {files} | {why} |".format(**{k:(v or '—').replace('|','/') for k,v in x.items()}))
L+=["","## 11. Tables Platform et globales (hors archive d'entreprise)","",
"Données Platform, catalogues, référentiels publics, files et caches techniques, sans rattachement à une entreprise. Exclues des archives Company, sauf les **référentiels nécessaires à l'interprétation** listés en §10 (`shared_reference`).","",
", ".join(f"`{x['t']}`" for x in glob),""]
open(''+__import__('sys').argv[2]+'','w').write('\n'.join(L))
print(len(ten), len(glob), cov, nat)
