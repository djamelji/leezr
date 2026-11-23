# Workforce 6.0 · 14 — Feuille de route unifiée

> **Révision du 2026-11-23.** Les deux trajectoires séparées (« MVP collaboratif » et « MVP plateforme ouverte ») sont remplacées par **une trajectoire unique**. Les **événements, la collaboration, le temps réel et la connectivité** forment le socle commun **F1**, construit une fois. Tous les lots suivants le consomment : aucun ne développe son propre mécanisme d'actualisation, de notification ou de diffusion.
>
> **Effort** : S ≈ 1 semaine · M ≈ 2-3 semaines · L ≈ 4-6 semaines, pour un développeur avec l'agent, recette comprise.

## 1. Vue d'ensemble

```mermaid
flowchart LR
  L0["L0 · Correctif SSRF<br/>(GO distinct)"] --> F1
  F1["F1 · Socle vivant<br/>outbox · bus · Reverb · LiveClient<br/>versions · conflits · contrats live<br/>preuve E2E 2 navigateurs"] --> F2
  F1 --> F3
  F1 --> F4
  F1 --> F5
  F2["F2 · Planning vivant<br/>+ échanges guidés<br/>+ centre de demandes"] --> F6
  F3["F3 · Cockpit vivant<br/>+ dossier vivant<br/>+ centre de communication (escalades)"] --> F6
  F4["F4 · Pointage multicanal<br/>web · app · borne · QR<br/>puis WhatsApp · Telegram"]
  F5["F5 · Ouverture<br/>API v1 · comptes de service · OAuth<br/>webhooks (consommateurs du bus)<br/>moteur d'intégration · connecteur universel<br/>paie générique fichier · SSO · SCIM"] --> F7
  F6["F6 · IA opérationnelle<br/>N1 assistance · N2 préparation<br/>(planning en langage naturel, import)<br/>N3 ordres permanents · MCP"]
  F5 --> F6
  F7["F7 · Partenaires et extensions<br/>Silae / ADP · paie bidirectionnelle<br/>notes de frais · communications probantes<br/>marketplace"]
  F3 --> F7
```

| Lot | Effort | Dépend de | Démontrable à la fin du lot |
|---|---|---|---|
| L0 | S | — | Webhook d'automatisation sûr ([18](18-ssrf-fix-plan.md)) |
| **F1** | L | L0 | Deux navigateurs, deux managers : présence, propagation en moins de 1 s, conflit expliqué, coupure et reprise, isolation (preuve E2E de [04](04-collaboration-realtime.md) §10) sur **shift, congé et pointage** |
| F2 | M | F1 | Planning collaboratif complet, échanges et cessions guidés, centre de demandes en direct |
| F3 | M | F1 | Cockpit RH vivant (lignes de la référence), complétude du dossier en direct, escalades |
| F4 | M | F1 (+ D-9, D-11 pour la messagerie) | Pointage web, app, borne et QR, puis WhatsApp et Telegram, avec présence en direct |
| F5 | L | F1 | API v1, webhooks signés, synchronisations ; bulletin déposé par un prestataire → portail et cockpit en direct |
| F6 | M | F2, F5 (outils), F1 | « Planifie la semaine 48 à Lyon… » → brouillon conforme → publication ; import Excel assisté ; MCP en lecture et en brouillon |
| F7 | L | F5, F3 (+ pilote signé) | Premier connecteur API, notes de frais, communications probantes (après vérification juridique Market) |

F2, F3, F4 et F5 peuvent avancer **en parallèle** après F1 : ils consomment le même socle. La durée totale **jusqu'à F6** est d'environ 5 à 6 mois avec une personne, environ 3 à 4 mois avec deux.

## 2. Détail des lots

### L0 — Correctif SSRF (S, GO distinct)

Spécification en [18](18-ssrf-fix-plan.md).

### F1 — Socle vivant (L)

- **Réutilise** :
  - `EventEnvelope` et `TopicRegistry` (étendus : `seq`, `version`, `origin`, audience) ;
  - `RealtimeClient` (qui devient `LiveClient`) ;
  - `DiffEngine`, `CompanyAuditLog`, `PlanningOperation` ;
  - `NotificationDispatcher` ;
  - l'outbox du planning (généralisée).
- **Construit** :
  - table `domain_events` (outbox, `seq` par Company) ;
  - dispatcher du bus avec consommateurs idempotents ;
  - transport Reverb (démon + proxy, après vérification d'exploitation) ;
  - repli SSE puis polling ;
  - client : séquence, déduplication, détection de trous, relecture, **indicateur honnête**, mode données périmées ;
  - trait `HasLockVersion` et réponse 409 normalisée ;
  - fusion par champ pour la fiche collaborateur ;
  - bloc `live` des manifestes et **test d'invariant**.
- **Premiers contrats** : shift, demande de congé, pointage (le minimum pour prouver les cas A, C et D).
- **Entités** : `domain_events`, `event_consumptions` ; colonnes `lock_version` (migrations additives, valeur par défaut 0).
- **Sécurité** : autorisation des canaux à chaque abonnement ; charges utiles sans données personnelles ; audience calculée par les droits.
- **Tests** : la preuve E2E en deux navigateurs, les critères de performance de [04](04-collaboration-realtime.md) §9, la concurrence MySQL, l'isolation.
- **Acceptation** : tous les critères de [04](04-collaboration-realtime.md) §9 et §10 sont atteints sur le clone, puis sur DEV avec le temps réel activé (D-12).
- **Risques** :
  - l'exploitation de Reverb sur l'hébergement ISPConfig. Parade : vérification préalable ; SSE et polling restent disponibles avec un indicateur honnête ;
  - les écrans existants sans version. Parade : version facultative et journalisée pendant la transition.

### F2 — Planning vivant + demandes (M)

Planning de [05](05-planning-cockpit-ux.md) §1 :

- grille ;
- détail au clic ;
- sites et équipes ;
- présence ;
- glisser-déposer versionné ;
- publication par instantané ;
- conformité ;
- appareils.

**Échanges et cessions guidés.** **Centre de demandes** unifié, en direct. Entité `shift_swap_requests` (machine à états).

### F3 — Cockpit, dossier, communication (M)

- **Cockpit** : les lignes de la référence ([05](05-planning-cockpit-ux.md) §3), cliquables et opérables sur place, et le fil d'activité.
- **Complétude** : devient une projection diffusée.
- **Centre de communication** : déduplication, regroupement, présence → pas d'e-mail redondant, **escalades**.

### F4 — Pointage multicanal (M)

1. Web, app (géolocalisation selon D-11), borne (appareil enregistré + PIN ou badge), QR tournant du site.
2. Passerelle messagerie : WhatsApp Business et Telegram, avec liaison vérifiée du numéro ou du compte et interprétation par l'IA en option.

Le **moteur reste unique** (`ClockInUseCase`). La présence en direct passe par le bus.

### F5 — Ouverture (L)

- Le contenu du plan précédent est conservé : API v1, identités machine, scopes, sensibilité, moteur d'intégration, connecteur universel, paie générique par fichier, supervision ([06](06-public-api.md), [07](07-universal-integration-engine.md)).
- **Nouveau** : les webhooks, les synchronisations et les entrées externes sont des **consommateurs ou producteurs du bus F1**, avec autorité, origine et anti-boucle.
- **OAuth** (*authorization code* + PKCE) avancé dans ce lot, car il sert aussi au serveur MCP (F6).
- **SSO, SCIM**.

### F6 — IA opérationnelle (M)

- **Registre des outils IA** déclaré par les modules.
- **Niveau 1** : assistance, explications, anomalies.
- **Niveau 2** : planning en langage naturel (modèle éditable → génération déterministe → validateur → corrections revalidées), remplacements, import Excel, intégration et départ, brouillons de workflow, de communication et de mapping.
- **Niveau 3** : ordres permanents (relances, rappels, synchronisations, brouillons récurrents).
- **Serveur MCP** ([10](10-ai-assistant.md) §6).

### F7 — Partenaires et extensions (L)

- Premier connecteur API (Silae de préférence, ou ADP), après qualification ([08](08-partner-connectors.md) §3) et pilote signé.
- Paie bidirectionnelle.
- **Notes de frais** (`workforce_expenses`).
- **Communications probantes**, après vérification juridique Market.
- Marketplace et OAuth pour applications tierces.

## 3. Ce que la trajectoire unifiée change

| Avant (plan du 2026-11-23 matin) | Maintenant |
|---|---|
| Temps réel ajouté dans le lot planning | Temps réel = **F1**, prérequis de tout |
| Webhooks dans un lot « intégration » séparé | Webhooks = consommateur du bus F1 |
| Notifications au lot 10 | Centre de communication en F3, alimenté par le même bus |
| IA au lot 11, en suggestions | IA en F6, en **agent à trois niveaux** sur des outils métier, avec MCP |
| Pointage hors périmètre | **F4 pointage multicanal** |
| Deux MVP | Un socle (F1), puis quatre lots parallèles qui le consomment |

## 4. Décisions nécessaires

| N° | Décision | Proposition |
|---|---|---|
| D-1 | Évolution de la doctrine ADR-561 : Workforce passe de « stabilisation » à « extension contrôlée » (pointage multicanal, échanges, notes de frais, communications probantes, IA) | **Confirmer**, puisque le propriétaire le demande, et l'inscrire dans un ADR de doctrine |
| D-2 | Identités machine | Sanctum sur `ApiClient` (comptes de service) + OAuth 2.1 (Passport) dès F5, pour les partenaires et MCP |
| D-3 | Classification de sensibilité des champs | 5 classes ; un champ non classé est traité comme sensible |
| D-4 | Moteur de cotisations et DSN existants | Gel, puis requalification en pré-paie |
| D-5 | Transport temps réel | **Reverb (WebSocket)**, avec SSE puis polling en repli, sous condition de la vérification d'exploitation |
| D-6 | Granularité des conflits de la fiche collaborateur | **Par champ** (fusion automatique des champs différents) |
| D-7 | Agrégateur d'API RH | Pas dans F5 ; à réévaluer en F7 |
| D-8 | Offres Free et Enterprise, quotas | Hors mission ; quotas proposés en [06](06-public-api.md) §6 |
| D-9 | WhatsApp et Telegram | WhatsApp Business (Meta) : fournisseur, modèles, coût, sous-traitance ; Telegram : option Company désactivée par défaut |
| D-10 | Fournisseur IA et exposition MCP | Fournisseurs autorisés par marché ; MCP en lecture et brouillon seulement |
| D-11 | Géolocalisation au pointage | Au moment du pointage seulement, par site, avec information du salarié ; validation RGPD par marché |
| D-12 | Activer le temps réel sur DEV (`REALTIME_DRIVER=null` aujourd'hui) | Oui, au début de F1, sur GO de déploiement |
| Q-2 | Logiciel de paie du premier pilote | À fournir |
