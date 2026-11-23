# Workforce 6.0 · 14 — Feuille de route par lot

> **Effort** : S ≈ 1 semaine · M ≈ 2-3 semaines · L ≈ 4-6 semaines · XL ≈ plus de 6 semaines, pour un développeur avec l'agent, recette comprise.
> **Prérequis transverse (lot 0, GO distinct)** : correctif SSRF de l'action `webhook` des automatisations ([12](12-security-compliance.md) §3).

## 1. Vue d'ensemble

```mermaid
gantt
  dateFormat  YYYY-MM-DD
  axisFormat  %b
  section Fondations
  L0 Correctif SSRF                    :l0, 2026-12-01, 3d
  L1 Socle collaboratif                :l1, after l0, 21d
  L2 Planning visuel                   :l2, after l1, 21d
  section Expérience
  L3 Cockpit RH                        :l3, after l2, 10d
  L4 Centre de demandes                :l4, after l3, 14d
  section Ouverture (MVP plateforme)
  L5 API publique v1                   :l5, after l1, 28d
  L6 Infrastructure d'intégration      :l6, after l5, 28d
  L7 Connecteur universel              :l7, after l6, 21d
  L9a Paie générique (fichier)         :l9a, after l7, 14d
  section Partenaires
  L8 Premier connecteur API            :l8, after l9a, 28d
  L9b Paie bidirectionnelle            :l9b, after l8, 21d
  section Intelligence et canaux
  L10 Notifications et automatisations :l10, after l6, 21d
  L11 Assistant IA RH                  :l11, after l4, 21d
  L12 Envois probants                  :l12, after l10, 21d
  L13 Marketplace et OAuth partenaires :l13, after l9b, 28d
```

Ces dates sont indicatives. Les lots 5-7 peuvent avancer **en parallèle** des lots 2-4, avec deux personnes.

## 2. Détail par lot

### L1 — Socle collaboratif et gestion des conflits (M)

- **Réutilise** : `DiffEngine`, `AuditLogger`, `PlanningOperation`, `EventEnvelope`, `TopicRegistry`, `NotificationDispatcher`.
- **Fonctions** :
  - `lock_version` sur shifts, demandes de congé, contrats, fiches et lignes de pré-paie ;
  - 409 normalisé et écran de résolution ;
  - événements après commit ;
  - adaptateur Reverb (D-5), avec la présence ;
  - reconnexion et réconciliation.
- **Entités** : colonnes `lock_version` (migrations additives, valeur par défaut 0, aucune réécriture de l'historique).
- **API** : `expected_version` côté SPA.
- **Événements** : `*.updated`.
- **Permissions** : inchangées ; les canaux sont autorisés par les politiques existantes.
- **Sécurité** : canaux privés par Company et par périmètre ; événements sans données.
- **Tests** : concurrence sur MySQL, isolation des canaux, rejeu, charge DEV.
- **Risques** :
  - exploitation de Reverb (démon, proxy) ;
  - régressions sur les écrans qui n'envoient pas encore de version. Parade : version facultative pendant une phase de transition, journalisée.
- **Acceptation** : deux managers ne peuvent plus s'écraser ; la présence est visible ; zéro fuite inter-Company.
- **Potentiel commercial** : élevé (démonstration).

### L2 — Planning visuel inspiré de TramitApp (M)

- **Réutilise** : les 4 vues, `PlanningBoardReadModel`, `ShiftRuleValidator`, `CoverageRequirement`, la publication.
- **Fonctions** :
  - grille collaborateurs × jours ;
  - couleurs par poste ou activité ;
  - bandeaux de congés et de repos ;
  - totaux et écart au contrat ;
  - ligne de couverture ;
  - glisser-déposer versionné ;
  - publication avec aperçu des notifications.
- **Entités** : aucune (au plus une couleur sur le poste, si elle est absente).
- **Événements** : `shift.published`, `shift.changed_after_publish`.
- **Tests** : E2E sur le clone (bureau, mobile, clair, sombre), 100 collaborateurs.
- **Acceptation** : la capture de référence (Q-1) validée par le propriétaire ; aucune régression des 4 vues.
- **Potentiel** : élevé.

### L3 — Cockpit RH (S)

- **Réutilise** : le moteur de widgets (ADR-741, 856, 857), sa disposition recommandée et `batchResolve`.
- **Fonctions** : widgets planning, présents, demandes, signatures, anomalies, connecteurs (dès L6), pré-paie (dès L9a).
- **Permissions** : droits existants par widget.
- **Acceptation** : chaque widget disparaît sans son module ou son droit ; aucun nouveau moteur.
- **Potentiel** : moyen.

### L4 — Centre de demandes et validations (M)

- **Réutilise** : les cas d'usage des congés, des feuilles de temps, des corrections de pointage et de la revue documentaire.
- **Fonctions** :
  - boîte unique ;
  - impact affiché ;
  - validation groupée lorsqu'elle est permise ;
  - **échanges de shifts entre pairs** (soumis à D-1).
- **Entités** : `shift_swap_requests` (si D-1 est accepté) ; le reste est en read-model.
- **Événements** : `shift.swap_requested`, `leave.*`, `timesheet.*`.
- **Acceptation** : zéro chemin de validation dupliqué ; chaque action passe par le cas d'usage du module.
- **Potentiel** : élevé.

### L5 — API publique Leezr v1 (L)

- **Réutilise** : Sanctum (jetons *tokenable* sur `ApiClient`), les cas d'usage, les limiteurs, l'audit, `DocumentConfidentiality`.
- **Fonctions** :
  - `/api/v1` ;
  - comptes de service et clés à scopes ;
  - ressources en lecture : collaborateurs, organisation, contrats (métadonnées), plannings, temps validés, absences ;
  - écritures limitées : absences demandées, pointages bruts, collaborateurs ;
  - ETag, If-Match, idempotence, erreurs RFC 9457 ;
  - OpenAPI ;
  - Company « bac à sable ».
- **Entités** : `api_clients`, `api_tokens`, `api_request_logs`, `idempotency_keys` ; classe de sensibilité des champs (D-3).
- **Permissions** : `integrations.api.view` et `integrations.api.manage` (Company) ; `view_api_policies` et `manage_api_policies` (Platform).
- **Sécurité** : intersection des droits, révocation en moins de 60 s, journal des lectures sensibles.
- **Tests** : isolation par route, instantanés des champs sensibles, quotas, idempotence.
- **Risques** : périmètre trop large en v1. Parade : la lecture d'abord, des écritures choisies.
- **Acceptation** : un DSI intègre la liste des collaborateurs et des absences en moins d'une journée, à partir de la documentation seule.
- **Potentiel** : élevé (grands comptes, argument « ouvert »).
- **5 bis (M)** : OAuth client credentials via Passport.

### L6 — Infrastructure universelle d'intégration (L)

- **Réutilise** : le motif `PaymentProviderAdapter`, `Billing/WebhookEvent` et la file des rejets, `ScheduledTaskRegistry`, l'hygiène de queue (P0-D), `WorkflowTriggerRegistry`.
- **Fonctions** :
  - connexions ;
  - secrets chiffrés ;
  - registre `external_ids` ;
  - moteur de synchronisation (plan, aperçu, exécution, conflits, garde-fous, anti-boucle) ;
  - outbox et webhooks sortants signés ;
  - entrants vérifiés ;
  - protection SSRF ;
  - supervision Company et Platform ;
  - réécriture de l'action `webhook` des automatisations.
- **Entités** : voir [07](07-universal-integration-engine.md) §1.
- **Permissions** : `integrations.view` et `integrations.manage` ; Platform `view_integration_health`.
- **Tests** : fournisseur factice bidirectionnel (boucle, conflit, volume, reprise), batterie SSRF.
- **Risques** : complexité. Parade : un seul fournisseur factice pour éprouver chaque règle avant tout partenaire.
- **Acceptation** :
  - aucune écriture silencieuse ;
  - reprise après interruption sans doublon ;
  - « Tout arrêter » effectif en moins de 60 s.
- **Potentiel** : indirect (il rend tout le reste vendable).

### L7 — Connecteur universel (M)

- **Réutilise** : l'import collaborateurs (aperçu), `TimeExportService`, le pipeline antivirus.
- **Fonctions** : import CSV ou XLSX générique avec simulation, modèles d'export, SFTP, webhooks entrants, lecture REST planifiée, mapping déclaratif, détection des doublons.
- **Acceptation** :
  - une Company relie un tableur ou un SFTP sans aide technique ;
  - aucun appel vers une adresse interne n'est possible.
- **Potentiel** : élevé (PME).

### L8 — Premier module partenaire (M à L, selon le fournisseur)

- **Condition d'entrée** : la grille de qualification ([08](08-partner-connectors.md) §3) est complète, et un pilote est signé.
- **Candidats** : Silae (préféré), ADP, PayFit.
- **Fonctions** : adaptateur, modèles de mapping, capacités découvertes, aperçu, envoi des variables, retour des statuts.
- **Acceptation** : une période réelle (ou de bac à sable) est envoyée, accusée et rapprochée de bout en bout sans ressaisie.

### L9 — Paie externalisée bidirectionnelle (L9a S, L9b M)

- **L9a** :
  - requalification en pré-paie : gel du moteur de cotisations, D-4 ;
  - contrôles des manquants ;
  - gel de période et régularisation ;
  - connecteur de paie générique (fichier) ;
  - portail et identité prestataire ;
  - bulletins par M5.2.
- **L9b** : retours via l'API du partenaire (accusés, rejets par ligne, bulletins si l'API les expose), réconciliation.
- **Acceptation** :
  - aucun bulletin chez le mauvais salarié ;
  - aucune variable envoyée deux fois ;
  - toute modification après envoi devient une régularisation.

### L10 — Notifications et automatisations (M)

- **Fonctions** :
  - 17 déclencheurs métier ;
  - actions `create_task` et `run_sync_flow` ;
  - canaux push (PWA) et SMS ;
  - WhatsApp, si D-9 l'accepte ;
  - plafonds de coût.
- **Acceptation** : les scénarios du document [11](11-notifications-certified-email.md) §4 fonctionnent de bout en bout sur le clone.

### L11 — Assistant IA RH (M)

- **Réutilise** : toute la passerelle IA.
- **Fonctions** : capacités du document [10](10-ai-assistant.md) §2, en propositions seulement.
- **Acceptation** :
  - zéro proposition non conforme au validateur ;
  - zéro donnée sensible dans les charges utiles ;
  - coût mesuré par Company.

### L12 — Emails probants et communications certifiées (M)

- **Condition** : contrat avec un prestataire qualifié (AR24 ou autre) et sa documentation obtenue.
- **Fonctions** : recueil et stockage du consentement, envoi validé par un humain, preuves archivées au coffre, facturation à l'usage.

### L13 — Extensions et marketplace (L)

- **Fonctions** :
  - OAuth authorization code avec PKCE ;
  - consentement Company ;
  - publication de connecteurs tiers après revue ;
  - versions et dépréciation ;
  - agrégateur (D-7) si décidé.

## 3. MVP réaliste

Le MVP « plateforme RH ouverte » enchaîne quatre lots :

- **L0** : sécurité ;
- **L5** : API en lecture, avec écritures choisies ;
- **L6** : moteur et webhooks signés ;
- **L9a** : paie générique par fichier, avec le portail du prestataire.

Il demande **≈ 10-12 semaines** et ne dépend d'aucun éditeur. Le **L1 + L2** (collaboratif et planning, ≈ 6 semaines) peut être mené en parallèle : c'est le MVP « démonstration ».

## 4. Décisions à prendre avant le GO

| N° | Décision | Proposition |
|---|---|---|
| D-1 | Doctrine ADR-561 : quelles extensions RH sont autorisées | Infrastructure et stabilisation : oui. Notes de frais, échanges entre pairs, envois probants, analytique : GO séparé. |
| D-2 | Identités machine | Sanctum sur `ApiClient` (MVP), puis Passport (OAuth) |
| D-3 | Classification de sensibilité des champs | 5 classes ; un champ non classé est traité comme sensible |
| D-4 | Moteur de cotisations et DSN existants | Gel, puis requalification en pré-paie |
| D-5 | Transport temps réel | Reverb + SSE en repli |
| D-6 | Granularité des conflits sur la fiche collaborateur | Ligne d'abord ; par champ si les retours l'exigent |
| D-7 | Recours à un agrégateur d'API RH | Pas au MVP ; à réévaluer au L13 |
| D-8 | Offres Free et Enterprise, quotas | Hors mission ; quotas proposés au [06](06-public-api.md) §6 |
| D-9 | WhatsApp, SMS | SMS au L10 ; WhatsApp sur demande client (sous-traitant Meta) |
| Q-1 | Capture TramitApp de référence | À fournir (non reçue) |
| Q-2 | Pilote de paie | Quel logiciel ou quel cabinet pour le premier client ? |
