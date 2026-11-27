# 2 — Inventaire réel (code de référence `3c6f217a`)

Ces chiffres sont **produits par script** (`scenarios/inventaire.php` ; trace `traces/inventaire-modules-routes.json`), pas
estimés. Les états sont relevés en lecture seule sur le clone marqué `leezr_audit_fa1`, reconstruit depuis leezr.

## 2.1 Volumétrie
| Élément | Nombre | Source |
|---|---|---|
| Modules déclarés | 52 : 26 Company, 26 Platform | `ModuleRegistry::definitions()` |
| Routes API Company | 719 | `app('router')` (préfixe `api/`, hors `api/platform`) |
| Routes API Platform | 423 | préfixe `api/platform` |
| Pages routées Company | 70 (+ 133 sous-composants `_*.vue`) | `resources/js/pages/company` |
| Pages routées Platform | 37 (+ 119 sous-composants) | `resources/js/pages/platform` |
| Pages hors espace (connexion, inscription, accueil…) | 10 | `resources/js/pages/*.vue` |
| Permissions Company traduites | 85 (toutes fr/en depuis ADR-912) | catalogue + invariant `Adr912I18nInvariantTest` |
| Permissions Platform | 53 | table `platform_permissions` |
| Entreprises dans le clone | 24 | `companies` |
| Activités (JobDomains) | 2 : `logistique`, `beta-services` | `jobdomains` |
| Marchés actifs | 2 : FR, GB | `markets` |
| Règles de marché | 37, **toutes « à revoir », 0 revue juridique** | `market_rule_sets.review_status`, `legal_reviewed_at` |
| Conventions collectives | 2 | `convention_collectives` |
| Automatisations / workflows configurés | 0 / 0 | `automation_rules`, `workflow_rules` |
| Connexions d'intégration | 0 | `integration_connections` |
| Prestations à l'acte (types / relevés) | 0 / 0 | `workforce_act_types`, `workforce_act_records` |
| Suite PHPUnit | 5 234 réussis, 13 ignorés, 0 échec | exécution du 2026-11-27 |
| Specs E2E | 227 fichiers, 572 tests | `tests/e2e` |

## 2.2 Modules Company
| Module | Type | Dépend de | Entrées de menu | Permissions | Statut commercial (manifeste) |
|---|---|---|---|---|---|
| core.dashboard (Accueil) | core | — | 1 | 0 | disponible |
| core.members (Personnes) | core | — | 1 | 5 | disponible |
| core.roles (Rôles) | core | — | 1 | 2 | disponible |
| core.documents (Documents) | core | — | 2 | 8 | disponible |
| core.settings (Paramètres) | core | — | 4 | 2 | disponible |
| core.billing (Abonnement & factures) | core | — | 1 | 1 | disponible |
| core.modules (Catalogue) | core | — | 1 | 1 | disponible |
| core.workflows (Automatisations) | core | — | 2 | 3 | disponible |
| core.audit (Journal) | core | — | 1 | 1 | disponible |
| core.jobdomain, core.notifications, core.support, core.theme, core.documentation | core | — | 0 | 0 à 2 | disponible |
| workforce (RH : personnes, temps, organisation) | addon | — | **11** | **20** | disponible |
| workforce_leave (Absences) | addon | workforce | 2 | 5 | disponible |
| workforce_planning (Planning) | addon | workforce | 1 | 5 | disponible |
| workforce_payroll (Pré-paie) | addon | workforce, workforce_leave | 1 | 3 | disponible |
| workforce_documents (Documents RH) | addon | workforce | 0 | 4 | disponible |
| workforce_contract (Contrats) | addon | workforce, workforce_documents | 1 | 3 | disponible |
| workforce_signature (Signature) | addon | workforce, workforce_documents | 1 | 5 | disponible |
| workforce_referral (Parrainage) | addon | workforce | 3 | 3 | disponible |
| logistics_shipments (Expéditions) | addon | — | 2 | 7 | disponible |
| logistics_fleet / logistics_tracking / logistics_analytics | addon | logistics_shipments | 0 | **0** | **preview** : coquilles sans permission ni écran (ADR-566 « pas de coquille vendable ») |

**Constat structurel (fait).** Le module `workforce` porte à lui seul 11 entrées de menu et 20 permissions : personnes,
temps, organisation, embauche, communication, contrats, réglages RH. L'interface reproduit cette découpe technique
(« un module = un espace »), ce qui explique l'impression d'accumulation (cf. ADR-911, constat A).

## 2.3 Modules Platform (26)
- **Clients** : Entreprises, Support, Messagerie (Email Hub), Notifications, Audience.
- **Offre** : Modules, Plans, Activités (JobDomains), Types de documents, Champs.
- **Réglementation** : Marchés (règles, jours fériés), Conventions, Modèles de contrat, Référentiels Workforce.
- **Finance** : Facturation, paiements, passerelle Stripe.
- **Accès** : Opérateurs, Rôles, Journal d'audit, Activité.
- **Système** : Santé, Alertes, Sécurité, Automatisations, Temps réel, IA, Traductions, Paramètres, Documentation.

## 2.4 Navigation réelle mesurée par profil (recette ADR-912, permissions explicites)
| Profil | Entrées latérales |
|---|---|
| Propriétaire | Accueil · À décider · Équipe › (Vue RH, Personnes, Embauches, Communication & reporting, Contrats) · Planning & temps › (Planning, Temps & pointages, Absences) · Documents · Préparation de la paie · Expéditions · Modules · Réglages : **17 entrées** |
| Planning seul (`workforce.view`, `planning_view`, `planning_manage`) | Accueil · Équipe › (Vue RH, Personnes, Communication, **Contrats**) · Planning · Réglages |
| Paie en lecture (`workforce.view`, `payroll_prepare`, `timesheet_view`) | Accueil · Équipe › (Vue RH, Personnes, Communication, **Contrats**) · Temps & pointages · Préparation de la paie · Réglages |
| Salarié | Accueil · **Temps & pointages** (page de gestion) · Mon espace · Mon activité |
| Indépendant | identique au salarié |
| Platform « Entreprises » | Clients › Entreprises |
| Platform super-admin | 17 entrées, 7 sections |

**Faits notables**
- **Une permission trop large**. `workforce.view` ouvre à elle seule tout l'espace Équipe : Vue RH, Personnes,
  Communication et le registre des Contrats, même pour un profil « planning seul » ou « paie en lecture ».
- **Un salarié** reçoit une page de gestion (« Temps & pointages »).
- **« Réglages »** apparaît pour presque tous les profils de gestion : Paramètres RH sont lisibles avec
  `workforce.view`.
