# Leezr Workforce 6.0 — Plan directeur (ADR-865, proposition)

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
| 04 | [Collaboration et temps réel](04-collaboration-realtime.md) | Versions, 409, après commit, Reverb ou SSE, isolation |
| 05 | [Planning et cockpit](05-planning-cockpit-ux.md) | Grille collaborative, cockpit, centre de demandes |
| 06 | [API publique](06-public-api.md) | `/api/v1`, identités machine, scopes, sensibilité, conventions |
| 07 | [Moteur d'intégration universel](07-universal-integration-engine.md) | Entités, cycle de synchronisation, webhooks, SSRF, connecteur universel |
| 08 | [Connecteurs partenaires](08-partner-connectors.md) | Vérification des API (ADP, Silae, Sage, Cegid, PayFit, Lucca, caisses), exemple ADP |
| 09 | [Paie et caisses de congés](09-payroll-and-leave-funds.md) | Pré-paie, gel du moteur de cotisations, retours, caisses |
| 10 | [Assistant IA RH](10-ai-assistant.md) | Capacités, garde-fous, coûts |
| 11 | [Notifications et envois probants](11-notifications-certified-email.md) | Chaîne unique, déclencheurs, trois niveaux de preuve, prestataires |
| 12 | [Sécurité et conformité](12-security-compliance.md) | Modèle de menace, **faille SSRF existante**, risques bidirectionnels |
| 13 | [Packaging commercial](13-pricing-packaging.md) | Familles de valeur, plans, coûts des partenaires |
| 14 | [Feuille de route](14-roadmap.md) | 13 lots + L0, MVP, décisions D-1 à D-9 |
| 15 | [Synthèse](15-executive-summary.md) | La réponse, les points à décider |

## Schémas

| Schéma | Emplacement |
|---|---|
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

Les deux prototypes sont **locaux, en développement seulement** (`devOnly`, refusés par le garde du routeur dans un build de production).

- Ils utilisent des données fictives et n'appellent aucune API.
- Ils n'ajoutent aucune entrée de menu.
- Ils utilisent les composants Vuetify et Vuexy et les conventions Leezr 5.0 (`lzr-card`, en-tête, bandeau de laboratoire).

| Proposition | Adresse | Captures |
|---|---|---|
| Planning collaboratif | `/company/design-lab/planning` | [bureau](captures/planning-desktop.jpg) · [conflit 409](captures/planning-conflict-desktop.jpg) · [sombre](captures/planning-dark.jpg) · [mobile](captures/planning-mobile.jpg) |
| Centre des intégrations | `/company/design-lab/integrations` (`?tab=catalogue\|api\|supervision`, `?detail=silae`) | [connexions](captures/integrations-desktop.jpg) · [détail](captures/integrations-detail-desktop.jpg) · [API, mode avancé](captures/integrations-api-desktop.jpg) · [supervision](captures/integrations-supervision-desktop.jpg) · [catalogue](captures/integrations-catalogue-desktop.jpg) · [sombre](captures/integrations-dark.jpg) · [mobile](captures/integrations-mobile.jpg) |

**Interactions démontrables** :

- **Planning** : glisser-déposer vers une case vide (le créneau devient brouillon), simulation d'une modification concurrente avec l'écran de résolution, ajout d'une suggestion IA en brouillon, info-bulle de contrôle légal.
- **Intégrations** : onglets, mode avancé (authentification et scopes), tiroir de détail, confirmation « Tout arrêter ».

Captures réalisées sur le clone de recette marqué (`leezr_audit842`), compte fictif propriétaire : aucune erreur JavaScript, aucun débordement horizontal, en bureau, sombre et mobile.

**Fichiers** :

- `resources/js/pages/company/design-lab/{planning,integrations}.vue` ;
- `LabBanner.vue` reçoit une propriété facultative `release`, valeur par défaut « Leezr 5.0 », sans changement pour les prototypes existants.
