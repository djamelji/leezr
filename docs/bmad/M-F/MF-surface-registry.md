# M-F — Registre des 243 surfaces (décision par surface)

> Source : `docs/bmad/M-E-audit/02-surface-inventory.md` (243 surfaces = pages + onglets routés). Aucune nouvelle audit.
> Décisions : **REFONDU** (livré, commit cité) · **CONSERVER** (gardé, avec la raison) · **À REFONDRE — MF-x** (lot de la feuille de route M-F qui la reconstruit) · **HORS PRODUIT** (dev-only, exclu du build).
> Les signaux de l'inventaire (DUP?, ORPHAN?, INCOMPLETE?…) sont repris : ils sont tranchés dans le lot indiqué.

## Synthèse

| Décision | Surfaces |
|---|---|
| CONSERVER | 6 |
| CONSERVER en MF-3B → MF-8 | 27 |
| CONSERVER → MF-8 | 6 |
| HORS PRODUIT | 14 |
| REFONDU — MF-3B | 8 |
| À REFONDRE — MF-4 | 20 |
| À REFONDRE — MF-5 | 7 |
| À REFONDRE — MF-6 | 6 |
| À REFONDRE — MF-7 | 35 |
| À REFONDRE — MF-8 | 114 |
| **Total** | **243** |

## Registre

| ID | URL | Décision | Détail | Signal M-E |
|---|---|---|---|---|
| PL-ROOT | `/platform` | À REFONDRE — MF-6 | Navigation et points d'entrée | – |
| PL-403 | `/platform/403` | CONSERVER → MF-8 | Page d'erreur ou d'état : harmonisation visuelle seulement | – |
| PL-404 | `/platform/:missing(.*)` | CONSERVER → MF-8 | Page d'erreur ou d'état : harmonisation visuelle seulement | – |
| PL-LOGIN | `/platform/login` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-FORGOT | `/platform/forgot-password` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-RESET | `/platform/reset-password` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-ACCESS-users | `/platform/access/users` | À REFONDRE — MF-5 | Rôles et accès | – |
| PL-ACCESS-roles | `/platform/access/roles` | À REFONDRE — MF-5 | Rôles et accès | DUP? (shared matrix, see §4.1) |
| PL-ACCESS-logs | `/platform/access/logs` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-ACCESS-people | `/platform/access/people` | À REFONDRE — MF-5 | Rôles et accès | DUP? (vs PL-COMPANY-members) |
| PL-ACCOUNT-account | `/platform/account/account` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PL-ACCOUNT-security | `/platform/account/security` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PL-ACCOUNT-inbox | `/platform/account/inbox` | À REFONDRE — MF-7 | Réglages et assistants | DUP? (naming vs PL-MSG-inbox) |
| PL-ACCOUNT-notifications | `/platform/account/notifications` | À REFONDRE — MF-7 | Réglages et assistants | DUP? (vs PL-SETTINGS-notifications) |
| PL-BILLING-overview | `/platform/billing/overview` | REFONDU — MF-3B | 4 indicateurs clés + ligne secondaire ; alertes et santé fusionnées en une liste « À traiter » actionnable (f17d9d2f) | – |
| PL-BILLING-subscriptions | `…/subscriptions` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-approvals | `…/approvals` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | DUP? (filtered view of the subscriptions tab) |
| PL-BILLING-invoices | `…/invoices` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-payments | `…/payments` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-dunning | `…/dunning` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-scheduled-debits | `…/scheduled-debits` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-credit-notes | `…/credit-notes` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-coupons | `…/coupons` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-settings | `…/settings` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | SETTING-ONLY? |
| PL-BILLING-wallets | `…/wallets` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-forensics | `…/forensics` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-governance | `…/governance` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-recovery | `…/recovery` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-reconciliation | `…/reconciliation` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-tariff-review | `…/tariff-review` | CONSERVER en MF-3B → MF-8 | Liste de supervision financière (preset tableau commun) : l'entrée — le tableau de bord — est refondue et y renvoie ligne par ligne ; gabarit des listes harmonisé avec le design system en MF-8 | – |
| PL-BILLING-CONSOLIDATED | `/platform/billing/consolidated-preview` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | ORPHAN? |
| PL-BILLING-INVOICE | `/platform/billing/invoices/:id` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | DUP? (code mirror of CO-BILLING-INVOICE) |
| PL-CATALOG-modules | `/platform/catalog/modules` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-CATALOG-jobdomains | `…/jobdomains` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-CATALOG-presets | `…/presets` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | DUP? INCOMPLETE? (guard mismatch, §3.4) |
| PL-CATALOG-contract-templates | `…/contract-templates` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-CATALOG-fields | `…/fields` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-CATALOG-documents | `…/documents` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-CATALOG-plans | `…/plans` | REFONDU — MF-3B | Libellés de plans dans la langue de l'interface, compteur traduit (f17d9d2f) | – |
| PL-COMMS-support | `/platform/communications/support` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-COMMS-documentation | `…/documentation` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-COMPANIES | `/platform/companies` | À REFONDRE — MF-6 | Navigation et points d'entrée | DUP? (extractions vs PL-COMPANY-extractions) |
| PL-COMPANY-overview | `/platform/companies/:id` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-COMPANY-configuration | `…/:id/configuration` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PL-COMPANY-billing | `…/:id/billing` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | DUP? (vs PL-BILLING-* filtered per company) |
| PL-COMPANY-modules | `…/:id/modules` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | – |
| PL-COMPANY-members | `…/:id/members` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs PL-ACCESS-people) |
| PL-COMPANY-support | `…/:id/support` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-COMPANY-extractions | `…/:id/extractions` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? |
| PL-COMPANY-activity | `…/:id/activity` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs PL-ACCESS-logs scope companies) |
| PL-COMPANY-CREATE | `/platform/companies/create` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (shares steps with PU-REGISTER) |
| PL-DASH-overview | `/platform/dashboard/overview` | À REFONDRE — MF-6 | Navigation et points d'entrée | – |
| PL-DASH-activity | `…/activity` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs PL-ACCESS-logs) |
| PL-DASH-funnel | `…/funnel` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-DOC-ARTICLE | `/platform/documentation/:slug` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-DOCTYPE | `/platform/documents/:id` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-JOBDOMAIN-REDIRECT | `/platform/jobdomains/:id` | CONSERVER | Adresse historique qui redirige — gardée pour les liens existants | REDIRECT |
| PL-JOBDOMAIN-modules | `/platform/jobdomains/:id/modules` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-JOBDOMAIN-functions | `…/functions` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-JOBDOMAIN-contracts | `…/contracts` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-JOBDOMAIN-rules | `…/rules` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-JOBDOMAIN-file | `…/file` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-LAB-DESIGN | `/platform/design-lab` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| PL-LAB-COMPONENTS | `/platform/design-lab/components` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| PL-LAB-MATRIX | `/platform/design-lab/matrix` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| PL-LAB-WIDGETS | `/platform/design-lab/widgets` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| PL-LAB-PRESENTATION | `/platform/presentation-lab` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| PL-LC-OVERVIEW | `/platform/live-cockpit/overview` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-LC-DEVICES | `/platform/live-cockpit/devices` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-LC-DEVICE | `/platform/live-cockpit/devices/:id` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-LC-DEVICE-CONTENT | `…/devices/:id/content` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-LC-PAIR | `/platform/live-cockpit/devices/pair/:code?` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-LC-METRICS | `/platform/live-cockpit/metrics` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-LC-PROFILES | `/platform/live-cockpit/profiles` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-LC-PROFILE | `/platform/live-cockpit/profiles/:id` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-LC-PROFILE-NEW | `/platform/live-cockpit/profiles/new` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-MARKET | `/platform/markets/:key` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-MSG-inbox | `/platform/messaging/inbox` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (name vs PL-ACCOUNT-inbox) |
| PL-MSG-templates | `…/templates` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-MSG-orchestration | `…/orchestration` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs PL-SETTINGS-notifications) |
| PL-MSG-logs | `…/logs` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-MSG-health | `…/health` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-MSG-settings | `…/settings` | À REFONDRE — MF-7 | Réglages et assistants | SETTING-ONLY? |
| PL-MODULE-general | `/platform/modules/:key` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-MODULE-features | `…/:key/features` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-MODULE-dependencies | `…/dependencies` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-MODULE-permissions | `…/permissions` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-MODULE-commercial | `…/commercial` | REFONDU — MF-3B | Vocabulaire « option / métier », noms de plans, prix « € HT/mois » (f17d9d2f) | – |
| PL-MODULE-companies | `…/companies` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-MODULE-advanced | `…/advanced` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-OPS-health | `/platform/operations/health` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-OPS-alerts | `…/alerts` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-OPS-security | `…/security` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-OPS-ai | `…/ai` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-OPS-usage | `…/usage` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-OPS-automations | `…/automations` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-OPS-realtime | `…/realtime` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-OPS-integrations | `…/integrations` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? |
| PL-ORGPRESETS | `/platform/organization-presets` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | DUP? (vs PL-CATALOG-presets) |
| PL-ORGPRESET | `/platform/organization-presets/:id` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| PL-PLAN | `/platform/plans/:key` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | – |
| PL-REFERENTIALS-REDIRECT | `/platform/workforce/referentials` | CONSERVER | Adresse historique qui redirige — gardée pour les liens existants | REDIRECT, INCOMPLETE? (guard mismatch §3.4) |
| PL-SETTINGS-general | `/platform/settings/general` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PL-SETTINGS-theme | `…/theme` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PL-SETTINGS-sessions | `…/sessions` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PL-SETTINGS-maintenance | `…/maintenance` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PL-SETTINGS-notifications | `…/notifications` | À REFONDRE — MF-7 | Réglages et assistants | DUP? (vs PL-MSG-orchestration, PL-ACCOUNT-notifications) |
| PL-SETTINGS-markets | `…/markets` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PL-SETTINGS-languages | `…/languages` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PL-SETTINGS-translations | `…/translations` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PL-SETTINGS-fx-rates | `…/fx-rates` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PL-SETTINGS-feature-flags | `…/feature-flags` | À REFONDRE — MF-7 | Réglages et assistants | INCOMPLETE? (HYP: odd permission reuse) |
| PL-SUPPORT-TICKET | `/platform/support/:id` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PL-USER | `/platform/users/:id` | À REFONDRE — MF-5 | Rôles et accès | – |
| CO-403 | `/company/403` | CONSERVER → MF-8 | Page d'erreur ou d'état : harmonisation visuelle seulement | – |
| CO-404 | `/company/:missing(.*)` | CONSERVER → MF-8 | Page d'erreur ou d'état : harmonisation visuelle seulement | – |
| CO-MODULE-UNAVAILABLE | `/company/module-unavailable` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | – |
| CO-AUDIT | `/company/audit` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | SETTING-ONLY? |
| CO-BILLING-plan | `/company/billing/plan` | REFONDU — MF-3B | Vue d'ensemble façon portail Stripe : lignes de l'abonnement, moyen de paiement, dernières factures, action Payer (e02f3c39) | – |
| CO-BILLING-invoices | `…/invoices` | REFONDU — MF-3B | Tableau 9 → 6 colonnes ; période sous le numéro, HT + TVA sous le montant (e02f3c39) | – |
| CO-BILLING-payment-methods | `…/payment-methods` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | – |
| CO-BILLING-closure | `…/closure` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | DUP? (vs CO-DATA) |
| CO-BILLING-activity | `…/activity` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | – |
| CO-BILLING-CONSOLIDATED | `/company/billing/consolidated-preview` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | ORPHAN? DUP? (962 noted `_BillingNextInvoice`) |
| CO-BILLING-INVOICE | `/company/billing/invoices/:id` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | DUP? (mirror PL-BILLING-INVOICE) |
| CO-BILLING-PAY | `/company/billing/pay` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | – |
| CO-CATALOGS-fields | `/company/catalogs/fields` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | DUP? (§4.4) |
| CO-CATALOGS-documents | `…/documents` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | DUP? |
| CO-DATA | `/company/data` | À REFONDRE — MF-7 | Réglages et assistants | DUP? (vs CO-BILLING-closure) |
| CO-LAB-COCKPIT | `/company/design-lab/cockpit` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| CO-LAB-INTEGRATIONS | `/company/design-lab/integrations` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| CO-LAB-PEOPLE | `/company/design-lab/people` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| CO-LAB-PLANNING | `/company/design-lab/planning` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| CO-LAB-WIDGETS | `/company/design-lab/widgets` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| CO-LAB-WORKSPACE | `/company/design-lab/workspace` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| CO-LAB-DEV | `/company/dev-lab` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
| CO-DOCS-todo | `/company/documents/todo` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-DOCS-company | `…/company` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-DOCS-people | `…/people` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs CO-PERSON-documents) |
| CO-DOCS-signatures | `…/signatures` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-DOCS-campaigns | `…/campaigns` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-DOCS-payslips | `…/payslips` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-DOCS-compliance | `…/compliance` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-DOCS-templates | `…/templates` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | SETTING-ONLY? |
| CO-DOCS-settings | `…/settings` | À REFONDRE — MF-7 | Réglages et assistants | SETTING-ONLY? |
| CO-INTEGRATIONS | `/company/integrations` | À REFONDRE — MF-7 | Réglages et assistants | ORPHAN? |
| CO-MEMBER-REDIRECT | `/company/members/:id` | CONSERVER | Adresse historique qui redirige — gardée pour les liens existants | REDIRECT, INCOMPLETE? (guard stricter than target, §3.4) |
| CO-MODULES | `/company/modules` | REFONDU — MF-3B | Catalogue en sections (recommandé, en service en liste compacte, à ajouter, autre offre, bientôt), prix visibles (b8415647, c1148409) | DUP? (offers vs CO-BILLING-plan, HYP) |
| CO-MODULE | `/company/modules/:key` | CONSERVER en MF-3B → MF-8 | Relue en MF-3B : structure commerciale correcte, vocabulaire « option » unifié ; harmonisation visuelle au design system en MF-8 | – |
| CO-NOTIFICATIONS | `/company/notifications` | À REFONDRE — MF-7 | Réglages et assistants | – |
| CO-PERSON-overview | `/company/people/:personRef` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-PERSON-profile | `…/:personRef/profile` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-PERSON-documents | `…/documents` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs CO-DOCS-people) |
| CO-PERSON-time | `…/time` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-PERSON-access | `…/access` | À REFONDRE — MF-5 | Rôles et accès | DUP? (vs CO-ROLES, §4.1) |
| CO-PEOPLE | `/company/people` | À REFONDRE — MF-6 | Navigation et points d'entrée | DUP? (two nav items, one target) |
| CO-PEOPLE-ROLES-REDIRECT | `/company/people/roles` | CONSERVER | Adresse historique qui redirige — gardée pour les liens existants | REDIRECT |
| CO-PROFILE-overview | `/company/profile/overview` | À REFONDRE — MF-7 | Réglages et assistants | SETTING-ONLY? INCOMPLETE? (single-tab shell) |
| CO-ROLES | `/company/roles` | À REFONDRE — MF-5 | Rôles et accès | DUP? (§4.1) |
| CO-SETTINGS | `/company/settings` | À REFONDRE — MF-6 | Navigation et points d'entrée | – |
| CO-SHIP-LIST | `/company/shipments` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-SHIP-CREATE | `/company/shipments/create` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-SHIP | `/company/shipments/:id` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-SUPPORT | `/company/support` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-SUPPORT-TICKET | `/company/support/:id` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WORKFLOWS | `/company/workflows` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | ORPHAN? |
| CO-WORKFLOW | `/company/workflows/:id` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | ORPHAN? |
| CO-WF-COCKPIT | `/company/workforce/cockpit` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (§4.5 "today" views) |
| CO-WF-COMMS | `/company/workforce/communications` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-CONTRACTS | `/company/workforce/contracts` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs CO-PERSON-documents contract) |
| CO-WF-DISCIPLINE-cases | `/company/workforce/discipline` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | INCOMPLETE? ("nothing pronounced before D5b", l.1-4 of the extract) |
| CO-WF-DISCIPLINE-settings | `…/discipline/settings` | À REFONDRE — MF-7 | Réglages et assistants | SETTING-ONLY? |
| CO-WF-DSN-REDIRECT | `/company/workforce/dsn` | CONSERVER | Adresse historique qui redirige — gardée pour les liens existants | REDIRECT |
| CO-WF-DSN | `/company/workforce/dsn/:id` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-EMPLOYEE-REDIRECT | `/company/workforce/employees/:id` | CONSERVER | Adresse historique qui redirige — gardée pour les liens existants | REDIRECT |
| CO-WF-HIRING | `/company/workforce/hiring` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-HIRING-FILE | `/company/workforce/hiring/:id` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-LEAVE-requests | `/company/workforce/leave` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-LEAVE-files | `…/leave/files` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-LEAVE-calendar | `…/leave/calendar` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs planning, HYP) |
| CO-WF-LEAVE-balances | `…/leave/balances` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-LEAVE-config | `…/leave/config` | À REFONDRE — MF-7 | Réglages et assistants | SETTING-ONLY? |
| CO-WF-ONBOARDING | `/company/workforce/onboarding` | À REFONDRE — MF-7 | Réglages et assistants | DUP? (vs module setup flows, HYP) |
| CO-WF-ORG-departments | `/company/workforce/organization/departments` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-ORG-roles | `…/organization/roles` | À REFONDRE — MF-5 | Rôles et accès | DUP? (naming, §4.1) |
| CO-WF-ORG-locations | `…/organization/locations` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-ORG-establishments | `…/organization/establishments` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-POSITION-overview | `/company/workforce/organization/positions/:id` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| CO-WF-POSITION-people | `…/positions/:id/people` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| CO-WF-POSITION-reprise | `…/positions/:id/reprise` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | – |
| CO-WF-PAYROLL-periods | `/company/workforce/payroll` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | INCOMPLETE? (UI-only masking acknowledged) |
| CO-WF-PAYROLL-regularizations | `…/payroll/regularizations` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-PAYROLL-declarations | `…/payroll/declarations` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-PAYRUN | `/company/workforce/payroll/:id(\d+)` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-PLANNING | `/company/workforce/planning` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-PLANNING-LIBRARY | `/company/workforce/planning/library` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | SETTING-ONLY? DUP? |
| CO-WF-REFERRALS-applications | `/company/workforce/referrals` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-REFERRALS-settings | `…/referrals/settings` | À REFONDRE — MF-7 | Réglages et assistants | SETTING-ONLY? |
| CO-WF-REQUESTS | `/company/workforce/requests` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs CO-WF-COCKPIT work centre) |
| CO-WF-REQUIREMENTS | `/company/workforce/requirements` | À REFONDRE — MF-4 | JobDomains, presets, données et documents exigés | DUP? (§4.4) |
| CO-WF-SETTINGS-general | `/company/workforce/settings/general` | À REFONDRE — MF-7 | Réglages et assistants | – |
| CO-WF-SETTINGS-worktime | `…/worktime` | À REFONDRE — MF-7 | Réglages et assistants | – |
| CO-WF-SETTINGS-convention | `…/convention` | À REFONDRE — MF-7 | Réglages et assistants | – |
| CO-WF-SETTINGS-timetracking | `…/timetracking` | À REFONDRE — MF-7 | Réglages et assistants | – |
| CO-WF-SETTINGS-contract | `…/contract` | À REFONDRE — MF-7 | Réglages et assistants | DUP? (vs CO-DOCS-templates) |
| CO-WF-SETTINGS-signature | `…/signature` | À REFONDRE — MF-7 | Réglages et assistants | – |
| CO-WF-TIME-cockpit | `/company/workforce/time` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (§4.5) |
| CO-WF-TIME-entries | `…/time/entries` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs EM-MYSPACE-today, HYP) |
| CO-WF-TIME-timesheets | `…/time/timesheets` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| CO-WF-TIMESHEET | `/company/workforce/time/:id(\d+)` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| EM-HOME | `/home` | À REFONDRE — MF-6 | Navigation et points d'entrée | DUP? (§4.5) |
| EM-MYSPACE-today | `/company/my-space/today` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs CO-WF-TIME-entries, HYP) |
| EM-MYSPACE-absences | `…/absences` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| EM-MYSPACE-documents | `…/documents` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| EM-MYSPACE-received | `…/received` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| EM-MYSPACE-payslips | `…/payslips` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| EM-MYSPACE-signatures | `…/signatures` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| EM-MYSPACE-exit-documents | `…/exit-documents` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| EM-MYSPACE-overview | `…/overview` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs EM-ACCOUNT-account) |
| EM-DELIVERIES | `/company/my-deliveries` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| EM-DELIVERY | `/company/my-deliveries/:id` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | DUP? (vs CO-SHIP, a different audience) |
| EM-REFERRALS | `/company/my-referrals` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| EM-ACCOUNT-account | `/account-settings/account` | À REFONDRE — MF-7 | Réglages et assistants | – |
| EM-ACCOUNT-security | `…/security` | À REFONDRE — MF-7 | Réglages et assistants | – |
| EM-ACCOUNT-notifications | `…/notifications` | À REFONDRE — MF-7 | Réglages et assistants | DUP? (naming vs CO-NOTIFICATIONS inbox) |
| PU-LANDING | `/` | REFONDU — MF-3B | Site public reconstruit : hero, capacités avec aperçus illustratifs, « Comment ça marche », tarifs depuis l'autorité commerciale, FAQ, SEO (214a7a0c, c1148409) | – |
| PU-404 | `/:error(.*)` (alias `/pages/misc/not-found/:error(.*)`) | CONSERVER → MF-8 | Page d'erreur ou d'état : harmonisation visuelle seulement | INCOMPLETE? (stale alias) |
| PU-LOGIN | `/login` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PU-FORGOT | `/forgot-password` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PU-RESET | `/reset-password` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PU-REGISTER | `/register` | REFONDU — MF-3B | Offre en direct, champs facultatifs repliés, plan repris des tarifs, recommandation taille + besoins appliquée au clic (214a7a0c, c1148409) | DUP? |
| PU-INVITATIONS | `/invitations` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PU-ONBOARDING | `/onboarding#t=` | À REFONDRE — MF-7 | Réglages et assistants | – |
| PU-REFERRAL | `/referral#t=` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PU-SIGN | `/sign/:token` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PU-AUDIENCE-CONFIRM | `/audience/confirm` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | ORPHAN? (HYP) |
| PU-AUDIENCE-UNSUB | `/audience/unsubscribe` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | ORPHAN? (HYP) |
| PU-MAINTENANCE | `/maintenance` | CONSERVER → MF-8 | Page d'erreur ou d'état : harmonisation visuelle seulement | – |
| PU-DISPLAY | `/display/:application?` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PU-HELP | `/help-center` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PU-HELP-TOPIC | `/help-center/:topicSlug` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PU-HELP-ARTICLE | `/help-center/:topicSlug/:articleSlug` | À REFONDRE — MF-8 | Refonte et harmonisation au design system commun | – |
| PU-UILAB | `/ui-lab` | HORS PRODUIT | Page dev-only, exclue du build de production — aucune refonte | LAB/DEV |
