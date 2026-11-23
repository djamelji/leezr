# Workforce 6.0 · 15 — Synthèse (révisée le 2026-11-23)

## Ce qui a changé depuis la première version

La première version avait bien posé l'API et l'architecture d'intégration, mais elle **sous-estimait l'expérience** : un espace RH **vivant**. La référence TramitApp, fournie depuis, est analysée scène par scène ([16](16-reference-tramitapp.md)).

Le plan est réorganisé autour d'un **socle vivant commun**. Le temps réel n'est plus un ajout au planning : c'est la fondation de tout Workforce.

## La réponse

**Leezr Workforce est un espace RH vivant.**

- Les salariés agissent depuis plusieurs appareils : app, web, borne, QR, WhatsApp et Telegram.
- Les managers collaborent sur les mêmes écrans, sans s'écraser.
- L'IA prépare et assiste, à trois niveaux, uniquement par les outils métier et avec les droits de l'utilisateur.
- Les modules communiquent par un bus d'événements unique.
- Les systèmes externes participent au même flux.
- Toute personne autorisée voit chaque changement **sans rechargement**, et l'indicateur « En direct » ne ment jamais.

```mermaid
flowchart LR
  A["Appareils et canaux<br/>app · web · borne · QR · WhatsApp · Telegram"] --> UC
  M["Managers · RH"] --> UC
  IA["Agent IA (outils, droits réels)"] --> UC
  X["Systèmes externes · MCP"] --> UC
  UC["Cas d'usage des modules<br/>(seule voie d'écriture, versions)"] --> O[("Outbox · seq")]
  O --> B["Bus d'événements"]
  B --> RT["Temps réel honnête"]
  B --> COM["Centre de communication"]
  B --> P["Projections : cockpit · présence · dossier · demandes · pré-paie"]
  B --> I["Webhooks · connecteurs"]
  B --> AU["Automatisations"]
```

## Les preuves livrées

| Livrable demandé | Où |
|---|---|
| Schéma global de Workforce collaboratif et temps réel | [17](17-live-scenarios.md) §0, [04](04-collaboration-realtime.md) §2 |
| Matrice événements → modules → utilisateurs → notifications | [04](04-collaboration-realtime.md) §8 |
| Matrice des conflits par ressource | [04](04-collaboration-realtime.md) §7 |
| Deux managers en simultané | [17](17-live-scenarios.md) §1 (+ cas B : deux RH sur une fiche, §2) |
| Pointage WhatsApp → présence en direct | [17](17-live-scenarios.md) §3 |
| IA → planning → contrôle → validation → publication | [17](17-live-scenarios.md) §4 |
| Externe → API → Workforce → événement temps réel | [17](17-live-scenarios.md) §8 et §9 |
| Cockpit RH fidèle à la référence | [05](05-planning-cockpit-ux.md) §3 + prototype `/company/design-lab/cockpit` |
| Roadmap unifiée | [14](14-roadmap.md) |
| Décisions produit nécessaires | [14](14-roadmap.md) §4 |
| Correctif SSRF indépendant | [18](18-ssrf-fix-plan.md) |

## Les choix techniques, vérifiés sur l'existant

1. **L'existant est en place, mais inactif sur DEV.**
   - Leezr a un SSE avec repli sur polling ;
   - le pointage passe par un moteur unique (`ClockInUseCase`) ;
   - planning, congés, documents, signature et bulletins existent.
   - Mais sur DEV, le temps réel est **désactivé** (`REALTIME_DRIVER=null`). Chaque flux SSE occupe un worker PHP-FPM, et il n'y a **ni séquence, ni reprise, ni versions**.
2. **Transport : Reverb (WebSocket)** pour la collaboration et la présence, avec SSE en repli et polling en dernier recours. Le choix reste soumis à une vérification d'exploitation du proxy sur l'hébergement.
3. **La cohérence ne dépend pas du transport** :
   - outbox ;
   - séquence par Company ;
   - déduplication ;
   - détection de trous et relecture ;
   - versions par ressource ;
   - fusion par champ sur la fiche collaborateur.

   Un message perdu coûte un délai, jamais une donnée fausse.
4. **Chaque module déclare son contrat vivant** : événements, conflits, audience, comportement hors ligne et historique. Un test d'invariant l'impose.
5. **Mesures** :
   - propagation p95 < 1 s ;
   - reconnexion < 5 s ;
   - 0 donnée fausse avec 5 % de pertes injectées ;
   - 0 effet dupliqué.

   **Preuve E2E** : deux vrais navigateurs, deux managers, des opérations simultanées.

## Prototypes (simulations clairement identifiées, aucun serveur)

| Prototype | Ce qu'on peut tester |
|---|---|
| `/company/design-lab/planning` | Changement de créneau (glisser), autre manager actif et sa modification en direct, conflit d'édition, génération IA à partir d'une phrase avec alerte de conformité et correction, approbation (échange, congé) avec la grille et la couverture mises à jour, notifications, coupure réseau et resynchronisation (Publier désactivé hors ligne) |
| `/company/design-lab/cockpit` | Scénario rejoué : pointage WhatsApp (présents 41 → 42), alerte IA puis validation, contrat signé sur mobile, congé et note de frais validés sur place, **bulletins déposés par un connecteur → 128 remis**, file d'événements hors ligne appliquée dans l'ordre à la reconnexion, « tout est à jour » |
| `/company/design-lab/integrations` | Connexions, catalogue, API et comptes de service, supervision (inchangé) |

Les deux premiers prototypes ont été rejoués automatiquement : **17/17 contrôles d'interaction**, 0 erreur JavaScript, 0 débordement horizontal, en bureau, sombre, tablette et mobile.

## Trajectoire

| Étape | Contenu | Effort |
|---|---|---|
| **L0** | Correctif SSRF (GO distinct) | S |
| **F1** | Socle vivant + preuve E2E à deux navigateurs | L |
| **F2 · F3 · F4 · F5** (en parallèle) | Planning vivant + échanges · cockpit, dossier et communication · pointage multicanal · ouverture (API, webhooks, connecteurs, SSO, SCIM) | M · M · M · L |
| **F6** | IA opérationnelle (trois niveaux) + MCP | M |
| **F7** | Premier partenaire API, notes de frais, communications probantes, marketplace | L |

## Ce que j'attends

1. **GO, ou corrections**, sur ce plan révisé.
2. **Décisions D-1 à D-12** ([14](14-roadmap.md) §4). Les plus structurantes :
   - **D-1** : évolution de la doctrine Workforce ;
   - **D-5** : Reverb ;
   - **D-9** : WhatsApp et Telegram ;
   - **D-11** : géolocalisation ;
   - **D-12** : activer le temps réel sur DEV.
3. **Un GO distinct** pour implémenter puis déployer le correctif SSRF ([18](18-ssrf-fix-plan.md)).
4. **Q-2** : le logiciel de paie du premier pilote.

Aucun développement ne commencera avant ces réponses.
