# Workforce 6.0 · 38 — Lot 6 : gouvernance Platform et expérience Employee mobile-first

> 2026-11-24 · ADR-897 · local, non poussé, non déployé. Base : lot 5.1 (`0b2b8d1e`). Écritures sur le clone
> `leezr_recipe_lot0` uniquement ; `leezr` lue seulement. Navigateurs de recette en Europe/Paris.

## 1. Diagnostic ciblé (code réel confronté aux documents 23, 24, 27 et aux lots 0 → 5.1)

### Platform

| Fonction | Interface existante | Accessible ? | Permission actuelle | Données réellement affichées | Écart | Composant réutilisé |
|---|---|---|---|---|---|---|
| Règles Market : consulter | Market › Règles (`_MarketRules.vue`, ADR-880) | oui | `manage_markets` (même droit pour lire, préparer, publier) | toutes les versions datées (en vigueur / programmée / passée, source, référence) | **pas de lecture seule** (`view_markets` absent) | page Market existante |
| Règles Market : préparer, simuler, publier | même onglet | oui | `manage_markets` | simulation = nombre de sociétés + valeur remplacée ; publication immédiate | **pas de brouillon, pas de validation, pas de quatre yeux, pas de droit de publication distinct** ; l'historique ne dit ni auteur ni approbateur | même onglet, `AppDrawer` |
| Référentiels Workforce (types de contrat, modèles de travail, politiques de pointage, types de congés) | **aucune** | non | — | — | constantes de code (`EmploymentContract::CONTRACT_TYPES`, `WORK_MODELS`, `TimePolicy::MODES`), types de congés de référence dans le seeder ; **invisibles pour Platform** ; bornes Market du pointage dans `market_rule_sets` (3 règles FR) | nouvelle page **unique** en lecture, liens vers Market › Règles pour les changements datés |
| Compatibilité Market / JobDomain | Modules › Disponibilité (ADR-863), JobDomains | oui | `view_modules`, `view_jobdomains` | modules par JobDomain | rien de Workforce-spécifique à dupliquer | — |
| Intégrations : catalogue | Opérations › Intégrations (ADR-871/879) | oui | **`manage_automations`** (droit d'un autre domaine) | fournisseurs avec état réel (disponible / accès partenaire / non livré), compteurs | **droit inadapté** ; état « non configuré » absent (signature externe sans identifiants) ; **quotas réels invisibles** (débit API par plan `ApiAuthenticate::RATE`, comptes de service par plan) | même onglet |
| IA | Plateforme › IA (fournisseurs, routage, usage, réglages) | oui | `view_ai` / `manage_ai` | fournisseurs, modèles, usage, santé | conforme ; `workforce_ai` activé pour **0** société sur `leezr` (désactivé par défaut) | inchangé |
| Notifications | Messagerie › Notifications, Paramètres › Notifications | oui | `manage_notifications` | sujets, canaux, activation | **aucun signal** quand un sujet déclaré n'est pas installé (cas réel : `workforce.request_decided` absent sur `leezr`) | même écran + service partagé avec `notifications:check-topics` |
| Temps réel | Opérations › Temps réel + Bus d'événements (ADR-880) | oui | `realtime.metrics.view`, `realtime.connections.view`, `realtime.governance` | compteurs seulement | conforme ; Reverb / SSE non activés sur `leezr.test` | inchangé |
| Menus | manifestes (`navItems`, `anyPermission`) | oui | par droit `view_` | — | nouvelles entrées à déclarer dans les manifestes | `ModuleManifest` |
| Données RH des sociétés | — | **non** (aucune route Platform ne lit une fiche) | — | compteurs seulement | conforme | — |

### Employee (Sal Arie, société 1, téléphone 390 px, avant)

| Fonction | Interface | Accessible ? | Données | Écart |
|---|---|---|---|---|
| Accueil | `/home` (PersonalHome) | oui | prochain créneau, pointage, documents à régulariser, congés en attente, soldes | bloc « Vue d'ensemble — Aucun indicateur » vide ; libellé « Journée terminée » (≠ lot 5.1) ; pas de « à signer » ; soldes sans distinction année / report / utilisable |
| Pointage | `/company/workforce/me` | oui | lot 5.1 (périodes, pauses, interruptions, nuit, modes A/B/C) | conforme, à préserver |
| Planning | carte « Mon planning » + échanges | oui | créneaux publiés | `/company/workforce/planning` = **403** pour le salarié (page manager) : correct, aucun lien n'y mène |
| Congés | carte « Mes congés » + demande | oui | solde par type = **vue annuelle** | droits de l'année, report et solde utilisable confondus (voir lot 5.1 §3) |
| Demandes | « Demandes & validations » | oui | boîte de **validation** (vide pour un salarié) | ses propres demandes sont réparties (congés, journées, frais) |
| Documents | Mon espace › Documents | oui | pièces demandées | **tableau tronqué sur téléphone** (colonnes coupées, état invisible) |
| Signatures | Mon espace › Signatures | oui | demandes réelles (Sal : aucune — exact ; Bob : 1 signée) | conforme |
| Bulletins | Mon espace › Bulletins | oui | bulletins publiés | conforme (aucun pour Sal) |
| Notifications | cloche | oui | décisions avec motif (lot 5) | pas de page dédiée (`/notifications` = 404) ; la cloche suffit |
| PWA | — | **non** | — | **aucun manifeste, aucun service worker** : non installable |

## 2. Plan (court)

**Platform**
1. Règles Market : `view_markets` (lecture), **propositions datées** (brouillon → validation → publication) avec `publish_market_rules` distinct ; **quatre yeux** selon la configuration (`leezr.governance.four_eyes`, activé par défaut) ; l'historique montre auteur et approbateur. Table `market_rule_proposals` (migration appliquée au clone seulement). La publication directe disparaît.
2. **Référentiels Workforce** : une page en lecture (`view_workforce_referentials`) — contrats et modèles de travail, modes de pointage et bornes Market en vigueur, types de congés de référence, compatibilités ; chaque changement daté renvoie vers Market › Règles.
3. Intégrations : droit `view_integrations` (au lieu de `manage_automations`), état « non configuré », quotas réels par plan.
4. Notifications : état d'installation des sujets (même service que `notifications:check-topics`).
5. Nouveaux droits jamais offerts automatiquement à un rôle historique (`notOfferedToAdmin`).

**Employee**
1. Soldes : **droits de l'année**, **report** (reste des années précédentes), **utilisable** (ce que contrôle une demande) ; aucune échéance affichée tant que le report n'est pas arbitré.
2. Accueil : bloc vide retiré, libellés du lot 5.1, compteur « à signer ».
3. Documents sur téléphone : liste lisible avec l'état réel.
4. PWA : manifeste installable vérifié par le navigateur ; **ni hors connexion ni notifications push** (non livrés, documentés).

## 3. Wireframes ciblés

```text
W-P1  Platform › Market FR › Règles                         [Préparer une version]
┌──────────────────────────────────────────────────────────────────────────┐
│ À valider (1)                                                            │
│  time.geo_retention   60 → 30 jours   effet 01/01/2027   par Opérateur A │
│  32 sociétés concernées · remplace la version du 01/05/2026              │
│                                     [Refuser (motif)]  [Valider et publier]│  ← publish_market_rules, ≠ auteur
├──────────────────────────────────────────────────────────────────────────┤
│ workforce_time · geo_retention                                            │
│  ● en vigueur 01/05/2026  60 j   code (référence)                         │
│  ○ programmée 01/01/2027  30 j   proposé par A · validé par B             │
└──────────────────────────────────────────────────────────────────────────┘

W-P2  Platform › Référentiels Workforce (lecture)
  [Contrats & modèles] [Pointage] [Congés] [Compatibilités]
  Pointage : A horaire · B journalier · C sans pointage
            Bornes FR en vigueur : mode C → dispositif requis (depuis …) · conservation position 60 j
            « Changer une borne » → Market › Règles

W-E1  Employee · Accueil (390 px)
  Bonjour Sal                         [Recommencer une période]
  Prochain créneau · Pointage du jour · À faire : 1 pièce, 0 signature
  Congés payés   Utilisable 2,08 j   (dont report 0 j · droits 2026 2,08 j)

W-E2  Mon espace › Documents (390 px)
  Carte d'identité        À fournir · échéance 26/11      [Déposer]
  Permis de conduire      Facultatif
```

## 4. Hors périmètre / dépendances

Édition des référentiels de code (types de contrat, modèles de travail) : nécessite de les sortir du code (table + migration + adaptation des moteurs) → lot séparé. Suspension d'un fournisseur par Platform (`revoke_integrations`) : aucun fournisseur externe connecté à suspendre. Notifications push, hors connexion : service worker non livré. Échéance des reports : arbitrage métier en attente (lot 5.1 §3).

## 5. Réalisé

### Pages réellement modifiées
| Page / fichier | Changement |
|---|---|
| `platform/markets/_MarketRules.vue` + `[key].vue` | proposition → validation / refus motivé / retrait ; bloc « À valider » ; auteur et validateur dans l'historique ; page ouverte aux lecteurs et validateurs sur l'onglet Règles seulement (les autres onglets restent `manage_markets`) |
| **nouvelle** `platform/workforce/referentials/index.vue` | Référentiels Workforce en lecture (4 onglets) |
| `platform/operations/_OperationsIntegrations.vue` | services Platform (signature externe, SMS, WhatsApp, recommandé) avec état réel ; quotas appliqués par plan ; droit `view_integrations` |
| `platform/settings/_SettingsNotifications.vue` | état d'installation des sujets (manquants, catégorie différente, non traduits) |
| `company/workforce/me.vue`, `components/home/PersonalHome.vue` | solde **utilisable** + report des années précédentes |
| `components/home/CompanyHome.vue` | plus de bloc « Vue d'ensemble » vide pour qui n'a ni indicateur ni droit d'en ajouter |
| `views/pages/account-settings/AccountSettingsDocuments.vue` | liste empilée sur téléphone (pièces à traiter d'abord), échéance lisible |
| `resources/views/application.blade.php`, `public/manifest.webmanifest`, `public/pwa/*` | application installable |

Écrans réutilisés sans changement : Market (page), Opérations › Temps réel / Bus d'événements, IA (fournisseurs, routage, usage), portail salarié (pointage lot 5.1, planning, contrat, congés), Mon espace › Bulletins / Signatures, cloche de notifications.

### Serveur
- `market_rule_proposals` (migration additive, **appliquée au clone seulement**) ; `MarketRulesController` : `propose`, `approve`, `reject`, `withdraw` ; la publication directe est retirée ; validation re-vérifiée au moment de la validation (date future, structure, date libre) ; `config/governance.php` (`four_eyes`, activée par défaut) ; audit `market_rule.version_proposed / published / rejected / withdrawn`.
- Droits : `view_markets`, `publish_market_rules`, `view_workforce_referentials`, `view_integrations` — jamais offerts automatiquement (`notOfferedToAdmin`) ; groupements `markets.readonly`, `markets.rules_publisher` ; menus par manifestes (`anyPermission`), y compris Opérations (intégrations) et Paramètres (notifications).
- `GET /markets/{key}` : un lecteur ne reçoit pas la liste des sociétés du Market.
- `NotificationTopicInstallCheck` : un seul contrôle pour la commande de déploiement et Platform.
- `LeaveBalanceReadModel::forEmployee` : `usable` (solde cumulé, ce que contrôle une demande) et `carried_over` ; un type avec un reste d'une année précédente apparaît même sans mouvement cette année. Aucune échéance calculée.

## 6. Recette

### Platform (clone, 4 opérateurs limités créés sur le clone seulement, aucun super-admin)
| Opérateur (droits) | Contrôle | Résultat |
|---|---|---|
| Auteur (`manage_markets`) | prépare `time.geo_retention` 60 → 30 j par le tiroir : simulation « 23 entreprise(s) concernée(s) à partir du 2027-01-03 », proposition créée | ✓ ; bouton « Valider » **absent**, validation par l'API **403** (quatre yeux et droit distinct) ; « Retirer ma proposition » présent |
| Validateur (`view_markets`, `publish_market_rules`) | page Market = onglet Règles seul, pas de « Nouvelle version » ; valide | version **programmée au 03/01/2027**, « proposée par Author Recette, validée par Publisher Recette » ; préparer une version **403** |
| Lecteur (`view_markets`, `view_workforce_referentials`, `view_integrations`) | Référentiels (4 onglets, bornes FR en vigueur + version programmée), Market › Règles en lecture, Intégrations (signature externe « Non configuré », SMS / WhatsApp / recommandé « Indisponible », quotas par plan) | ✓ ; écritures **403** (proposition, modification d'un Market, liste des sociétés, configuration IA) ; `companies` du Market **null** |
| Supervision (`manage_notifications`, `realtime.metrics.view`, `view_ai`) | Paramètres › Notifications : « Les 47 sujets déclarés sont installés » (clone synchronisé) ; Temps réel | ✓ ; règles Market, vidage temps réel, écriture IA **403** |
| Menus | chaque opérateur ne voit que ses entrées (Référentiels · Paramètres · Opérations) ; chaque entrée s'ouvre | ✓ 0 erreur JS |
| Téléphone sombre | Référentiels › Pointage | 0 débordement |

Sur `leezr` (lecture) : `notifications:check-topics` signale `workforce.request_decided` manquant — **non synchronisé** (pas de GO) ; l'écran Platform l'affichera de la même façon.

### Employee (clone, société 1, téléphone 390 px)
| Contrôle | Résultat |
|---|---|
| Accueil | pointage du jour, « Période terminée », pièces à régulariser, congés en attente, soldes ; **plus de bloc vide** ; 0 débordement |
| Planning / contrat | cartes « Mon planning » et « Mon contrat » présentes |
| Pointage multiple (Bob) | « Recommencer une période » → période 2 → sortie ; carte des périodes ✓ (lot 5.1 préservé) |
| Demande de congé | tiroir réel (RTT, 29/12) → **201** |
| Décision | refus RH motivé → cloche : « Votre demande : refusée — RTT du 29 déc. 2026… Motif : Inventaire de fin d'année » ; la demande est « refusée » avec son motif |
| Soldes | CP 0,08 j utilisable / RTT 2 j utilisable (report 0 : aucune donnée antérieure sur le clone ; cas avec report prouvé par test) |
| Documents | liste téléphone : 5 pièces, la pièce demandée d'abord (état « Demandé », échéance, message), 0 débordement ; tableau conservé sur ordinateur |
| Signatures (Bob) | « Avenant au contrat (exemple) — Signé — Télécharger » (états réels) |
| Cross-tenant | `me`, `me/leaves`, `signature/me` avec la société 2 → **403** |
| Sombre | accueil, portail, Mon espace, documents : 0 débordement, 0 erreur |

### PWA (vérifiée dans Chrome, protocole DevTools)
Manifeste servi (`application/manifest+json`), lu sans erreur ; **0 erreur d'installabilité** dans un profil normal (seule erreur en navigation privée : « in-incognito ») ; contexte sécurisé. **Aucun service worker** : pas de mode hors connexion, pas de notifications push — non livrés. iOS (« Sur l'écran d'accueil ») : balises présentes, **non testé sur un appareil**.

## 7. Non livré / dépendances
- Édition des référentiels définis par le code (types de contrat, modèles de travail) : lot séparé (sortir du code + migration + moteurs).
- Suspension d'un fournisseur par Platform : aucun connecteur tiers en service.
- Échéance des reports de congés : arbitrage métier (aucune expiration activée).
- Mode hors connexion et notifications push : service worker à concevoir (stratégie de cache, données RH sur l'appareil).
- `leezr.test` : migration `market_rule_proposals` et `system:sync` non appliqués (GO distinct) — l'onglet Règles y reste lisible (sans propositions) et la préparation répond « migration en attente » tant que la table n'existe pas.

## 8. Tests (résultats exacts)

- **PHP complet** : 5 045 réussis, **0 échec**, 13 ignorés (après correction de 5 échecs propres au lot : liste des droits « explicites seulement » d'ADR-852 et menu Platform attendus mis à jour volontairement ; groupement manquant pour `view_integrations` ; page déplacée à `platform/workforce/referentials/index.vue` selon la convention route ↔ page ; transaction de validation sortie du contrôleur dans `MarketRuleProposalService`). Nouveaux : `Adr897PlatformGovernanceTest` (4, dont l'environnement non migré), `LeaveLifecycleTest::test_employee_balances_split_year_rights_carry_over_and_usable`.
- **E2E (clone)** : libre-service M7, portail HR-UX-2, pointage, congés (workflow, registre), isolation deux sociétés, droits, ux4, e3r-r4, Platform (navigation, administration, consommation), premier jour A→Z — **36 réussis, 1 ignoré, 0 échec** après correction de 3 échecs **de données accumulées sur le clone** (jamais du produit) : plage de congé recoupant une demande d'une exécution précédente (le test choisit désormais une plage libre ; le message de refus est désormais affiché par l'aide `clickAndExpectApi`) ; créneau du lendemain déjà couvert → la règle de sureffectif demande une confirmation, désormais **exercée** (signature du serveur rejouée) dans `ux4` et `hrux4`.
- **Build** : vert. **Console / réseau** : 0 erreur JS sur toutes les pages parcourues ; les seuls 4xx sont les refus volontaires de la recette (403 attendus).
- Captures de référence suivies : inchangées (123 → 123).

Données historiques : pointages n° 27, 1243 et 1258, congés et soldes historiques, réglages Platform administrés — **non modifiés** ; `system:sync` et migration **non lancés sur `leezr`**.
