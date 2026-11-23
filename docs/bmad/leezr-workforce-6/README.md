# Leezr Workforce 6.0 — Plan directeur (ADR-865, proposition consolidée le 2026-11-23)

> Mission d'**analyse, de conception et de planification uniquement** (2026-11-23).
> - Aucun développement métier, aucun module, aucune migration, aucune permission modifiée.
> - Aucune écriture en base, aucun push, aucun déploiement.
> - **En attente du GO du propriétaire.**

## Documents

| N° | Document | Contenu |
|---|---|---|
| 01 | [Capacités existantes](01-existing-capabilities.md) | Inventaire avec preuves : existant, réutilisable, à améliorer, manquant, redondant |
| 02 | [Vision produit](02-product-vision.md) | Trois piliers, doctrine (D-1), personae, principes |
| 03 | [Architecture des modules](03-module-architecture.md) | Module, fournisseur, connexion, identité ; manifeste ; dépendances ; menus |
| 04 | [Socle vivant](04-collaboration-realtime.md) | **Réécrit** : état réel, transport et cohérence, contrat `live` des modules, matrices des conflits et des événements, mesures, preuve E2E à deux navigateurs |
| 05 | [Expériences vivantes](05-planning-cockpit-ux.md) | **Réécrit** : planning, pointage multicanal, cockpit fidèle à la référence, dossier vivant |
| 06 | [API publique](06-public-api.md) | `/api/v1`, identités machine, scopes, sensibilité, conventions |
| 07 | [Moteur d'intégration universel](07-universal-integration-engine.md) | Entités, cycle de synchronisation, webhooks, SSRF, connecteur universel |
| 08 | [Connecteurs partenaires](08-partner-connectors.md) | Vérification des API (ADP, Silae, Sage, Cegid, PayFit, Lucca, caisses), exemple ADP |
| 09 | [Paie et caisses de congés](09-payroll-and-leave-funds.md) | Pré-paie, gel du moteur de cotisations, retours, caisses |
| 10 | [Agent IA RH](10-ai-assistant.md) | **Réécrit** : trois niveaux, outils métier, ordres permanents, MCP |
| 11 | [Centre de communication](11-notifications-certified-email.md) | **Réécrit** : sans doublon, escalades, trois niveaux de preuve, prestataires |
| 12 | [Sécurité et conformité](12-security-compliance.md) | Modèle de menace, **faille SSRF existante**, risques bidirectionnels |
| 13 | [Packaging commercial](13-pricing-packaging.md) | Familles de valeur, plans, coûts des partenaires |
| 14 | [Feuille de route consolidée](14-roadmap.md) | **Consolidée** : phases 0 à 7, existant / à développer, décisions D-1 à D-13 (avec « owner ? ») |
| 15 | [Synthèse](15-executive-summary.md) | La réponse, les preuves, les points à décider (**révisé**) |
| 16 | [Référence TramitApp](16-reference-tramitapp.md) | Les 7 scènes analysées, les écarts avec le plan initial |
| 17 | [Scénarios vivants](17-live-scenarios.md) | Schéma global ; cas A à F ; WhatsApp → présence ; IA → publication ; externe → temps réel |
| 18 | [Correctif SSRF (L0)](18-ssrf-fix-plan.md) | Spécification et tests ; GO distinct |
| 19 | [Source de vérité RH](19-employee-single-source-of-truth.md) | Doublon `employee-2` diagnostiqué ; matrice des sources canoniques ; réconciliation réversible ; deux RH sur une fiche |
| 20 | [Contrat et avenants](20-contracts-amendments.md) | Contrat principal, avenant (seul nouvel objet), situation à une date, intégrité, wireframe |
| 21 | [Politiques de suivi du temps](21-time-attendance-policies.md) | Modes A, B, C ; héritage Company → poste → collaborateur ; changement de poste ; géolocalisation ; wireframe |
| 22 | [Simplicité Company](22-company-configuration-simplicity.md) | Trois niveaux de réglage, un réglage = un éditeur, menu compact, fiche unifiée (wireframe) |
| 23 | [Direction UX/UI](23-ux-ui-product-guidelines.md) | Principes Platform, Company, Employee ; composants réutilisés ; navigation ; 5 parcours ; états temps réel ; accessibilité ; wireframes W1 à W8 |
| 24 | [Gouvernance Platform](24-platform-workforce-governance.md) | Responsabilités, existant vs manquant, matrice Platform / Company / Employee, RBAC par action, versionnement, parcours, wireframes W9 à W12 |

## Schémas

| Schéma | Emplacement |
|---|---|
| **Matrice Platform / Company / Employee** | [24 §3](24-platform-workforce-governance.md) |
| **RBAC Platform par action** | [24 §4](24-platform-workforce-governance.md) |
| **Wireframes W1 à W12** | [23 §7-8](23-ux-ui-product-guidelines.md) · [24 §7](24-platform-workforce-governance.md) |
| **Matrice des sources canoniques RH** | [19 §2](19-employee-single-source-of-truth.md) |
| **Matrice d'héritage du pointage** | [21 §4](21-time-attendance-policies.md) |
| **Wireframes** : fiche unifiée · contrat et avenants · réglages de pointage | [22 §4](22-company-configuration-simplicity.md) · [20 §4](20-contracts-amendments.md) · [21 §8](21-time-attendance-policies.md) |
| **Workforce vivant (global)** | [17 §0](17-live-scenarios.md) · [04 §2](04-collaboration-realtime.md) |
| **Matrice événements → modules → utilisateurs → effets** | [04 §8](04-collaboration-realtime.md) |
| **Matrice des conflits par ressource** | [04 §7](04-collaboration-realtime.md) |
| **Deux managers simultanés · WhatsApp → présence · IA → publication · externe → temps réel** | [17 §1, §3, §4, §8](17-live-scenarios.md) |
| Pointage multicanal | [05 §2](05-planning-cockpit-ux.md) |
| Architecture générale | [02 §1](02-product-vision.md) |
| Dépendances des modules | [03 §3](03-module-architecture.md) |
| Menus Company et Platform | [03 §6](03-module-architecture.md) |
| Gestion des conflits (409) | [04 §2](04-collaboration-realtime.md) |
| Flux bidirectionnels et cycle de synchronisation | [07 §2](07-universal-integration-engine.md) |
| Webhooks et événements | [07 §3](07-universal-integration-engine.md) |
| Exemple ADP | [08 §4](08-partner-connectors.md) |
| Système maître par donnée (paie) | [09 §2](09-payroll-and-leave-funds.md) |
| Chaîne de notifications | [11 §1](11-notifications-certified-email.md) |
| Feuille de route par lot | [14 §1](14-roadmap.md) |

## Système maître par donnée (vue d'ensemble)

| Donnée | Maître | Sens par défaut | Écriture externe |
|---|---|---|---|
| Collaborateurs (identité de travail) | Leezr, ou le SIRH du client si déclaré | Leezr → partenaire ; lecture d'un SIRH possible | Via les cas d'usage, avec contrôle de version |
| Données personnelles et sensibles | Leezr | Sortie seulement avec un scope dédié | Non (v1) |
| Postes, services, sites | Leezr | Sortant | Limitée |
| Contrats (métadonnées) | Leezr | Sortant | Limitée |
| Planning, shifts | **Leezr** | Sortant | Non |
| Temps validés | **Leezr** | Sortant | Pointages bruts seulement |
| Congés | Déterminé par connexion (Leezr **ou** SIRH tiers, jamais les deux) | Selon le maître | Demandes seulement |
| Variables de paie | **Leezr (producteur)** | Sortant | Non |
| Cotisations, net, DSN | **Logiciel de paie** | — (jamais dans Leezr) | — |
| Bulletins PDF | **Logiciel de paie** | Entrant | Dépôt seulement |
| Accusés, rejets | Prestataire | Entrant | Oui (statuts) |
| Statut de synchronisation | Connecteur (moteur) | Interne | — |

## Prototypes

Ils sont **locaux, en développement seulement** (`devOnly`), avec des données fictives et **aucun appel serveur**.

- Toute action « distante » (autre manager, salarié, IA, connecteur, réseau) est une **simulation**, déclenchée depuis un panneau marqué « Simulation ».
- Ils utilisent Vuetify et Vuexy, les conventions Leezr 5.0 et V22.

| Proposition | Adresse | Captures |
|---|---|---|
| Planning vivant | `/company/design-lab/planning` | [initial](captures/p1-planning-initial.jpg) · [autre manager](captures/p2-planning-other-manager-change.jpg) · [conflit](captures/p3-planning-conflict.jpg) · [IA : demande](captures/p4-planning-ai-ask.jpg) · [IA : alerte serveur](captures/p5-planning-ai-alert.jpg) · [après approbation](captures/p6-planning-after-approval.jpg) · [hors ligne](captures/p7-planning-offline.jpg) · [publié](captures/p8-planning-published.jpg) · [sombre](captures/planning-dark.jpg) · [tablette](captures/planning-tablet.jpg) · [mobile](captures/planning-mobile.jpg) |
| Cockpit RH vivant | `/company/design-lab/cockpit` | [initial](captures/c1-cockpit-initial.jpg) · [hors ligne avec file d'attente](captures/c2-cockpit-offline-queue.jpg) · [tout est à jour](captures/c3-cockpit-all-done.jpg) · [sombre](captures/cockpit-dark.jpg) · [tablette](captures/cockpit-tablet.jpg) · [mobile](captures/cockpit-mobile.jpg) |
| Centre des intégrations | `/company/design-lab/integrations` | [connexions](captures/integrations-desktop.jpg) · [détail](captures/integrations-detail-desktop.jpg) · [API](captures/integrations-api-desktop.jpg) · [supervision](captures/integrations-supervision-desktop.jpg) · [catalogue](captures/integrations-catalogue-desktop.jpg) · [sombre](captures/integrations-dark.jpg) · [mobile](captures/integrations-mobile.jpg) |

**Vérification** (clone marqué `leezr_audit842`, compte fictif propriétaire) : 17/17 contrôles d'interaction rejoués automatiquement, 0 erreur JavaScript, 0 débordement horizontal, en bureau, sombre, tablette et mobile. Les captures `planning-desktop` et `planning-conflict-desktop` de la première version sont conservées pour comparaison.

**Fichiers** :

- `resources/js/pages/company/design-lab/{planning,cockpit,integrations}.vue` ;
- `LabBanner.vue` (propriété facultative `release`).
