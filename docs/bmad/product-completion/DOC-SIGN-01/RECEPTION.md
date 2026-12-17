# DOC-SIGN-01 — Annulation d'un document / d'une signature sur la fiche salarié : la demande de signature restait active

Branche `fix/doc-sign-cancel-01` (depuis le candidat R0 `7bfd2d2e`). Commit local uniquement : ni push, ni merge, ni PROD.

## 1. Reproduction (avant correctif)

**Parcours du propriétaire** — fiche salarié → rubrique « Documents & contrats » → Avenants → avenant avec document
généré envoyé en signature électronique (salarié + représentant) → « Annuler l'avenant » (motif saisi).

Constat sur le code `7bfd2d2e` :

| Surface | Observé avant correctif |
|---|---|
| Avenant | `cancelled` (seul objet modifié) |
| Demande de signature | **reste `pending`** : liens de signature valides |
| Espace salarié « Mes signatures » | **« À signer »**, bouton Signer actif, la cérémonie publique **accepte la signature** |
| Compteur « à signer » (accueil, badge Mes documents) | **1** |
| Priorités / « À traiter » (`signatures_pending`) | **1** |
| Registre `/company/documents/people?view=generated` + fiche | **« En attente de signature »** |
| Rappels | « Relancer » toujours possible (la demande est active) |
| Prestataire externe | aucune annulation envoyée (aucune méthode d'annulation dans le contrat d'adaptateur) |
| Journal | ni événement `cancelled` de signature, ni audit `signature.cancelled` |
| Écrans ouverts | aucun événement temps réel pour les signatures : rien ne bouge sans rechargement |

Preuves :
- **Test de caractérisation** `tests/Feature/DocSign01CancellationPropagationTest.php`, commit `04b5efbe` (écrit AVANT le
  correctif) : **4 rouges / 5** sur `7bfd2d2e` — la demande reste `pending` après (a) annulation de l'avenant, (b)
  annulation en masse des avenants ouverts avec le contrat, (c) abandon système d'un contrat brouillon ; (d) une double
  annulation répond 422. Le 5e (signature complétée conservée) était déjà vert : comportement à préserver.
- **Playwright sur clone de recette** (`leezr_recipe_doc1`, port 8994, deux sessions RH + salarié) — voir §6.

## 2. Causes (file:line sur `7bfd2d2e`)

**Sources canoniques**
- Statut du document : `GeneratedDocument` est **immuable** hormis les champs de signature
  (`app/Core/Documents/GeneratedDocument.php:39` `MUTABLE_FIELDS`), machine `none → pending → signed|declined`
  (`:31`). Il n'existe **aucun statut « annulé » de document généré** ni d'action d'annulation d'un document généré.
- Statut de signature : `SignatureRequest` (`app/Modules/Workforce/Signature/Models/SignatureRequest.php:18`, transitions
  `:58`). L'état affiché d'un document est **dérivé** de la dernière demande (ADR-772,
  `app/Modules/Workforce/ReadModels/GeneratedDocumentReadModel.php:238` et `:252` `REQUEST_STATE`) : la colonne
  `generated_documents.signature_status` n'est qu'une projection.
- Relations : demande → document `generated_document_id` (`SignatureRequest.php:112`), sujet métier copié
  (`subject_type/subject_id` : `employee`, `contract`, `contract_amendment`…) ; l'avenant référence `document_id` et
  `signature_request_id` (`app/Core/Workforce/EmploymentContractAmendment.php:51-52`). Pas de « version » distincte :
  l'empreinte `document_sha256` + `document_version` sont figées sur la demande.
- Mécanisme d'annulation existant : `CancelSignatureRequestUseCase` (`…/Signature/UseCases/CancelSignatureRequestUseCase.php:19`)
  — transition, révocation des liens, événement de preuve, audit. **Aucun appel au prestataire.**
- Événements de domaine : journal de preuve append-only `SignatureEventRecorder::record` (`…/Services/SignatureEventRecorder.php:17`),
  audit `AuditLogger::logCompany`, temps réel `LiveEvents::record` via les observateurs `WorkforceLive::boot`
  (`app/Modules/Workforce/Live/WorkforceLive.php`) — **aucun observateur pour `SignatureRequest`**.
- Prestataire : contrat `SignatureProviderAdapter` (`…/Providers/Contracts/SignatureProviderAdapter.php:20`) sans
  annulation ; webhooks appliqués par `ApplyProviderWebhookOutcomeUseCase` (ignore silencieusement une demande terminée).
- Consommateurs (tous dérivés du statut de la demande, donc corrects dès que la demande l'est) : cérémonie
  (`RecordSignerActionUseCase.php:81` refuse une demande inactive), « Mes signatures » / compteur
  (`MySignatureReadModel.php:39`), priorités (`HomePrioritiesReadModel.php:80`), rappel (`RemindSignatureRequestUseCase`
  n'accepte que pending/partially_signed), expiration planifiée.

**Causes racines**
1. `AmendmentService::cancel` (`app/Modules/Workforce/Contract/Amendments/AmendmentService.php:232`) annule l'avenant
   **sans toucher à sa demande de signature** — c'est le bug du propriétaire.
2. `AmendmentService::cancelOpenForContract` (`:244-248`) annule les avenants `to_sign` par un `update()` en masse :
   demandes laissées actives, et **ni observateur (pas d'événement temps réel) ni audit** par avenant. Appelé par la fin
   de collaboration, le départ et le remplacement de contrat.
3. `CancelDraftContractUseCase` (`app/Modules/Workforce/UseCases/CancelDraftContractUseCase.php:44`) n'annule les
   signatures que si `$actor !== null` : l'abandon **par le système** (départ, `DepartureService.php:198`) laisse la
   demande signable ; il ignore aussi les demandes `draft` (`:47`).
4. Pas de chemin d'annulation canonique : chaque source ré-implémentait (ou oubliait) la cascade ; l'annulation n'était pas
   idempotente (422 au second clic).
5. Pas d'événement temps réel `signature.*` : aucun écran ouvert (fiche, registre, Mes signatures, compteurs) ne pouvait
   se mettre à jour.
6. Pas de propagation au prestataire externe ni d'état honnête de cette propagation.

## 3. Conception retenue

- **Réparation des données laissées par le bug** : `php artisan workforce:signature-cancel-orphans` (simulation) puis
  `--apply` — à lancer une fois après déploiement (décision de mise en production : propriétaire / ChatGPT).
 (dans le moteur existant, aucune seconde source de vérité)

- **Un seul chemin** : `CancelSignatureRequestUseCase`
  - `execute()` : explicite (tiroir signature). **Idempotent** sur une demande déjà annulée (même réponse, pas de second
    événement ni audit, premier motif conservé). Refus 422 sur une demande `completed/declined/expired/failed`.
  - `cancelActiveFor(company, actor?, documentIds, subjectType, subjectId, reason)` : cascade depuis une SOURCE
    (documents + sujet métier) ; ne touche jamais une demande terminale. Acteur `system` accepté et tracé.
  - Chaque annulation : transition, révocation des liens, événement de preuve `cancelled`, audit `signature.cancelled`
    (avec `document_id`), état prestataire, propagation après commit.
- **Sources branchées** : `AmendmentService::cancel` (même transaction, ordre de verrous demande → contrat → avenant,
  identique à la complétion de signature ; **corrigé en round 2** : cette affirmation était fausse pour les chemins de fin de collaboration / départ / remplacement de contrat, qui prenaient le verrou de séquence des événements temps réel avant les demandes — voir §9, R2-1), `cancelOpenForContract` (avenant par avenant :
  observateur + audit + signatures), `CancelDraftContractUseCase` (acteur nul accepté, demandes `draft` incluses).
- **Événement de domaine** : observateur `SignatureRequest::saved` dans `WorkforceLive` → `signature.<statut>` et
  `signature.provider_cancellation`. Audience calculée serveur : périmètre du salarié concerné (mêmes règles que la fiche) +
  signataires ayant un compte + initiateur. Un membre hors périmètre ne reçoit rien (testé).
- **Temps réel** (Reverb/Echo + polling existants, `useLiveRefresh`) : fiche (documents, signatures), registre des
  documents générés, vue Signatures, tiroir de signature, « Mes signatures », store de l'espace personnel (compteur
  d'accueil + badge « Mes documents »), priorités de l'accueil, « À traiter » des Documents. La session qui agit appelle
  `live.resync()` après l'annulation : ses propres sections suivent immédiatement (sans attendre le prochain poll).
- **Prestataire** : capacité `CancelsEnvelopeRemotely` (implémentée par l'adaptateur externe : `POST {api}/envelopes/{ref}/cancel`,
  seul un 2xx vaut confirmation — un 409 peut signifier « déjà signé chez lui »). État `metadata.provider_cancellation` :
  `not_required` (interne / sandbox) → `pending` → `confirmed` | `failed` (après 5 tentatives, événement + audit
  `signature.provider_cancel_failed`). Tentative après commit (job), reprises automatiques par le passage horaire
  `workforce:signature-expire`, reprise manuelle `POST /workforce/signature/{id}/provider-cancellation/retry`
  (permission `workforce_signature.manage`, périmètre). L'UI affiche l'état réel — jamais « annulée chez le prestataire »
  sans confirmation.
- **Événements tardifs / désordonnés** : un webhook signé/refusé/complété sur une demande terminée ne change rien mais
  est conservé (`late_event_ignored`) : une signature faite chez le prestataire après l'annulation est visible, jamais
  appliquée en silence ni perdue.
- **Preuves** : un document déjà signé n'est jamais annulé ni supprimé ; une signature `completed` reste `completed`,
  son fichier scellé et l'état `signed` du document restent (testé). Le document généré et son fichier restent dans le
  dossier après annulation.

## 4. Matrice des surfaces (après correctif)

| Surface | Attendu | Après | Preuve |
|---|---|---|---|
| Document | marqué annulé, conservé | état de signature `cancelled`, fichier conservé | PHP test 1 ; Playwright (registre « Annulée ») |
| Demande en attente | annulée | `cancelled`, liens révoqués, motif | PHP tests 1, 4, 5 |
| Espace salarié | signature impossible | « Annulé », `can_sign=false`, cérémonie refusée | PHP test 1 ; Playwright (sans rechargement) |
| Tableau de bord | compteur à jour | `signatures_to_sign=0`, badge 0 | PHP test 1 ; Playwright |
| Notifications | rappels arrêtés | « Relancer » 422, aucune notification, tâche planifiée n'y touche pas | PHP test 6 |
| Priorités / À traiter | retirée | `signatures_pending=0` | PHP test 1 ; Playwright |
| Prestataire | propagée si possible | `confirmed` après 2xx ; `pending`/`failed` honnêtes ; reprise | PHP tests 8, 9 |
| Journal d'activité | annulation tracée | 1 événement de preuve + 1 audit (système ou utilisateur) | PHP tests 1, 2, 5 |
| Historique document | préservé | document + fichier conservés ; signature complétée intacte | PHP tests 1, 3 |
| Temps réel | écrans ouverts à jour | `signature.cancelled` livré à RH et au salarié, pas à un tiers | PHP test 7 ; Playwright deux sessions |

## 5. Tests

`tests/Feature/DocSign01CancellationPropagationTest.php` (11 tests) :
1. parcours du propriétaire : toutes les surfaces ;
2. double annulation idempotente (demande seule ×2 puis avenant) ;
3. avenant signé annulé avant sa date : signature, fichier scellé et état `signed` conservés ; annulation de la demande refusée ;
4. annulation des avenants ouverts avec le contrat (+ événement temps réel désormais émis) ;
5. abandon système d'un contrat brouillon (acteur `system`) ;
6. rappels arrêtés (422, aucune notification, tâche planifiée) ;
7. temps réel deux sessions + membre hors périmètre (flux `/api/live/events`) ;
8. propagation prestataire confirmée ;
9. échec prestataire : `pending` → reprises planifiées échelonnées → `failed` (événement + audit) → reprise RH → `confirmed` ; 422 ensuite ; 403 sans droit ;
10. webhook tardif après annulation : journalisé, jamais appliqué ;
11. commande de réparation `workforce:signature-cancel-orphans` : simulation par défaut, `--apply` n'annule que les demandes
    actives dont la source est annulée (acteur système, motif « réparation DOC-SIGN-01 »), idempotente.

`tests/js/doc-sign-live-surfaces.test.mjs` (11 tests) : chaque surface s'abonne à `signature.*`, l'espace personnel se
rafraîchit, l'avis prestataire ne lit que l'état serveur, libellés fr/en présents.

`tests/e2e/doc-sign-01-cancel-recipe.spec.js` : parcours réel sur clone, deux sessions.

Résultats : voir §6.

## 6. Résultats

**Commits** : `04b5efbe` (test de caractérisation, rouge), `2859fe9b` (correctif), `385ccc44` (commande de réparation).

| Vérification | Résultat |
|---|---|
| Caractérisation sur `7bfd2d2e` (avant) | 4 rouges / 5 (`pending` au lieu de `cancelled` ×3, 422 sur double annulation) |
| `DocSign01CancellationPropagationTest` (après) | **11/11 verts, 195 assertions** |
| `TenantScopeBypassGuardTest` | vert (lecture système toujours filtrée par `company_id`, aucune entrée ajoutée à la liste d'exceptions) |
| `--filter 'Invariant\|Architecture\|Boundary'` | **114 tests OK** (2 ignorés préexistants) |
| Suite JS `npm run test:js` | **147/147** (dont 11 nouveaux) |
| ESLint fichiers touchés | aucune erreur ajoutée (comptes par fichier ≤ base) |
| Suite PHP complète (vendor copié, FULL_COPY=1) | **6701 tests, 152 993 assertions, 0 échec, 0 erreur** (8 ignorés, préexistants) |

**Playwright, clone jetable `leezr_recipe_doc1` (reference-env.sh, horloge 2027-01-20, port 8994), deux sessions
simultanées RH (owner) + salarié (`salarie@leezr.test`), annulation de l'avenant par l'UI de la fiche :**

| Mesure | Avant (backend `7bfd2d2e`) | Après |
|---|---|---|
| Statut de la demande | `pending` | `cancelled` |
| Ligne « Mes signatures » du salarié, page ouverte sans rechargement (40 s) | « À signer » inchangé | « Annulé » |
| Badge « Signatures » (Mes documents) sans rechargement | 1 | 0 |
| `signatures_to_sign` (espace personnel) | 1 | 0 |
| Priorités `signatures_pending` | 1 | 0 |
| Libellés « En attente » restants sur la fiche RH (session qui agit) | 2 | 0 |
| Document dans le dossier / état affiché | présent / `pending` | présent / `cancelled` |

Captures : `test-results/doc-sign-01/{before,after}-{1..4}-*.png` (non versionnées). La passe « avant » sert le backend
de `7bfd2d2e` avec le front corrigé (le défaut est entièrement côté serveur). La demande laissée active par la passe
« avant » a ensuite été réparée sur le clone par `workforce:signature-cancel-orphans --apply` (1 trouvée, 1 annulée,
puis 0). Le clone a été supprimé en fin de recette.

Note d'environnement : `Adr853PdfsigOpenBasedirTest` (3 tests) échoue avec le `vendor/` en liens symboliques (open_basedir) ;
vert avec `FULL_COPY=1 scripts/worktree-vendor.sh` — sans lien avec DOC-SIGN-01.

## 7. Questions produit ouvertes (non tranchées)

1. **Annuler un document généré lui-même** (attestation, contrat) : aujourd'hui seul l'objet métier (avenant, contrat
   brouillon) ou la demande de signature s'annule ; un `GeneratedDocument` est immuable et n'a pas d'état « annulé ».
   Faut-il une action « annuler / remplacer ce document » (statut documentaire `void/superseded`) ? Pour un document
   **déjà signé** : annulation interdite, ou seulement « révoqué / remplacé par » avec la preuve conservée ?
2. **Avenant signé annulé avant sa date d'effet** (déjà permis par ADR-867) : la signature complétée reste une preuve
   valable d'un acte signé par les deux parties. Faut-il exiger un avenant de résiliation signé, ou une mention sur le
   document signé ?
3. **Annulation de la demande seule** (depuis le tiroir signature) alors que l'avenant reste « à signer » : l'avenant
   reste bloqué (`to_sign` sans demande active ; même situation après un refus ou une expiration). Le ramener en
   brouillon pour renvoi, ou proposer « renvoyer en signature » ?
4. **Prévenir le signataire** par e-mail qu'une demande a été annulée (aujourd'hui son lien devient simplement invalide).
5. Le compteur de priorités `signatures_pending` ne compte que `pending`, pas `partially_signed` (préexistant, hors périmètre) — l'élargir ?
6. L'expiration planifiée ne propage pas non plus au prestataire (même mécanisme réutilisable) — à étendre ?

## 8. Hors périmètre relevé pendant la recette

- Registre `/company/documents/people` : le sélecteur segmenté « Demandes / Documents générés » se chevauche
  visuellement (libellés superposés) — préexistant, sans lien avec DOC-SIGN-01.

## 9. Round 2 — réserves de la revue indépendante (GO WITH RESERVATIONS)

Chaque réserve a été vérifiée dans le code avant correction ; chaque correctif a un test écrit d'abord ROUGE
(`tests/Feature/DocSign01CancellationPropagationTest.php`, tests préfixés `test_r2_`). Les tests de garde (« retirer X doit
rendre un test rouge ») ont été vérifiés par mutation : la ligne retirée → test rouge, puis restaurée.

### R2-1 (IMPORTANT) — ordre des verrous : séquence d'événements ↔ demandes de signature
- **Vérifié.** `LiveEvents::record` verrouille la ligne `company_event_sequences` de la société jusqu'au commit. Le chemin
  signature verrouille donc « demande → (contrat → avenant) → séquence ». `TerminateEmployeeUseCase` enregistrait d'abord
  l'employé (`Employee::updated` → événement → **verrou de séquence**) puis verrouillait les demandes (avenants / brouillons) :
  ordre inverse. Idem `DepartureService::schedule/correct` (sauvegarde de l'employé avant `applyFor`) et
  `DepartureService::applyFor` à partir du 2ᵉ contrat (les événements du 1ᵉʳ contrat tiennent la séquence). En plus,
  `ActivateContractUseCase` écrivait le contrat remplacé (verrou de ligne) avant de verrouiller ses demandes, alors que la
  complétion verrouille demande → contrat (`AmendmentService::recordSignature`). L'affirmation « pas d'inversion de verrous »
  du §3 était fausse : corrigée.
- **Correctif retenu** : nouvel ordre canonique unique « employé → demandes → contrat → avenant → séquence ».
  `CancelSignatureRequestUseCase::lockActiveForEmployee()` verrouille (par id croissant) toutes les demandes actives
  susceptibles d'être annulées par une sortie (sujets contrat / avenant de l'employé et documents générés pour eux). Appelé
  en tête de transaction, avant toute écriture : `TerminateEmployeeUseCase` (après verrou de la ligne employé, comme le départ),
  `DepartureService::schedule`, `::correct` et `::applyFor` (passage quotidien, réembauche), `ActivateContractUseCase`. Les
  verrous pris plus loin dans la cascade ne font que reprendre des lignes déjà tenues.
- **Pourquoi pas « événements après commit »** : `LiveEvents` est un outbox (ADR-868) consommé aussi par les notifications /
  webhooks ; l'écrire après commit casserait l'atomicité pour toute l'application (événement perdu si le processus meurt
  entre commit et écriture) et changerait un contrat Core. Verrouiller les demandes d'abord est local aux 4 points d'entrée
  et aligne tout sur l'ordre que la complétion de signature et `AmendmentService::cancel` suivaient déjà.
- **Tests** : `test_r2_termination_…`, `test_r2_departure_applied_at_once_…`, `test_r2_departure_applied_by_the_daily_run_with_two_contracts_…`,
  `test_r2_a_superseded_contract_…`, `test_r2_amendment_cancel_locks_its_requests_before_the_contract_and_the_event_sequence`.
  SQLite ignore `FOR UPDATE` : le test remplace la grammaire de la connexion par une grammaire qui marque le verrou dans un
  commentaire SQL, trace l'ordre des instructions (`R` lecture verrouillante des demandes, `C`/`CW` contrat, `SEQ` séquence)
  et rejoue chaque lecture verrouillante pour connaître les lignes verrouillées. Il prouve **l'ordre d'acquisition des verrous
  demandé par le code** (aucune demande verrouillée pour la première fois après la séquence ; demandes avant contrat) — **pas**
  un interblocage MySQL réel (non reproductible de façon fiable dans la suite).
  Rouge avant correctif : traces `SEQ,SEQ,SEQ,R,…` (fin de collaboration, départ immédiat), demande du 2ᵉ contrat verrouillée
  après la séquence (passage quotidien), `CW,R,…` (remplacement de contrat). Mutation : retirer `lockActiveSignatures` de
  `AmendmentService::cancel`, ou le pré-verrou de `applyFor` / `ActivateContractUseCase` → rouge.

### R2-2 (IMPORTANT) — « confirmed » sans aucun 2xx
- **Vérifié.** `ExternalSignatureAdapter::cancelEnvelope` revenait silencieusement si `hasRemoteEnvelope()` était faux, et
  `hasRemoteEnvelope()` dépendait de la configuration courante (`api_base`/`api_key`) : configuration retirée ⇒ tentative
  « réussie » ⇒ `confirmed` sans appel. `markPending` écrivait `not_required` pour une demande ayant une vraie référence
  prestataire dès que la configuration manquait (et `adapterFor` masque en PROD un adaptateur DEV-only).
- **Correctif** : `hasRemoteEnvelope()` ne dépend que de `provider_reference` (hors `ext-sandbox-`). `cancelEnvelope()` lève
  une exception s'il n'y a pas d'enveloppe ou pas de configuration. `markPending` résout l'adaptateur sans la garde PROD ;
  un prestataire introuvable mais ayant émis une référence (non interne) ⇒ `pending`, jamais `not_required`.
- **Tests** : `test_r2_without_provider_configuration_a_real_envelope_is_never_reported_cancelled` (état `pending`, erreur
  « not configured », aucun événement `provider_cancel_confirmed`, aucun appel HTTP, `cancelEnvelope` lève) et
  `test_r2_a_sandbox_envelope_needs_no_propagation`. Rouges avant correctif.

### R2-3 (IMPORTANT) — course sur l'état prestataire
- **Vérifié.** `attempt()` lisait l'état sans verrou avant l'appel HTTP puis réécrivait sous verrou sans revérifier : un
  échec tardif rétrogradait un `confirmed`, deux succès produisaient deux événements `provider_cancel_confirmed`. `markPending`
  fixait `next_attempt_at = now` : le passage planifié et le job pouvaient partir en même temps.
- **Correctif** : sous le verrou, abandon si l'état n'est plus `pending` (ou `failed` pour la reprise RH) — jamais de
  rétrogradation ni de second événement. `next_attempt_at` = maintenant + 5 min à l'annulation (la 1ʳᵉ tentative appartient au
  job ; le filet planifié reprend si le job est perdu). **409 non traité comme confirmé** : la sémantique documentée de
  l'adaptateur est « un 409 peut signifier déjà SIGNÉ chez le prestataire » — l'assimiler à une annulation serait faux.
- **Tests** : `test_r2_a_concurrent_failed_attempt_never_downgrades_a_confirmation`, `test_r2_two_concurrent_confirmations_record_a_single_event`
  (tentative concurrente simulée pendant l'appel HTTP de la première), `test_r2_the_scheduler_does_not_race_the_job_right_after_the_cancellation`.
  Rouges avant correctif ; mutation (retrait de la revérification / `next_attempt_at = now`) → rouges.

### R2-4 (MINEUR) — acteur des annulations RH
- **Vérifié.** `cancelOpenForContract` était appelé sans acteur depuis `TerminateEmployeeUseCase`, `DepartureService::closeContracts`
  (aussi `CancelDraftContractUseCase` avec `null`) et `ActivateContractUseCase` : audit `system` pour une action RH
  (`AuditLogger` : clé `actorId` présente à `null` ⇒ `system`).
- **Correctif** : l'acteur réel est transmis (utilisateur authentifié pour la fin de collaboration, `$actor` du départ
  enregistré / corrigé / réembauche, `$request->user()` pour l'activation). Le passage quotidien d'un départ à sa date reste
  `system` (c'est bien le système qui l'applique).
- **Tests** : `test_r2_termination_…`, `test_r2_departure_applied_at_once_…`, `test_r2_a_superseded_contract_…` (audit
  avenant + `signature.cancelled` = RH). Rouges avant correctif (`null`).

### R2-5 (SÉCURITÉ — reclassé par l'architecte) — audience temps réel hors société
- **Vérifié.** Signataires (compte), initiateur et compte de l'employé étaient ajoutés sans contrôle d'appartenance ; la
  diffusion `user.{id}` (`LiveAudience::channels`) ne filtre pas (seul le resync `canSee` le faisait).
- **Correctif** : l'audience `signature.*` est filtrée sur les membres actuels (adhésion non suspendue) de la société.
- **Test** : `test_r2_the_signature_live_audience_is_limited_to_current_members` (signataire non membre, initiateur suspendu
  absents des utilisateurs et des canaux) et `test_r2_security_a_former_member_and_former_initiator_receive_nothing_on_their_user_channel`
  (adhésion supprimée avant l'annulation : aucun événement `signature.*` sur `user.{id}`, `canSee` faux). Mutation (retrait du
  filtre) → les deux rouges.
- Hors périmètre relevé : `employeeAudience(self: true)` ajoute aussi le compte de l'employé sans contrôle d'adhésion pour
  les autres événements Workforce (préexistant) ; un filtrage central dans `LiveAudience::channels` serait le correctif général.

### R2-6 (MINEUR) — rejeu d'un webhook
- **Vérifié.** Un `completed` rejoué sur une demande déjà `completed` écrivait `late_event_ignored` dans le journal de preuve.
- **Correctif** : un rejeu de l'état déjà connu (completed→completed, declined→declined, failed→failed, signataire déjà
  signé→signed) redevient un no-op ; un événement réellement tardif (signature après annulation) reste journalisé.
- **Test** : `test_r2_a_replayed_completion_webhook_writes_nothing` (rouge avant : 2 `late_event_ignored`) ; le test 10 du
  §5 (signature tardive journalisée) reste vert.

### R2-7 (MINEUR) — passage de reprise non borné / non isolé
- **Vérifié.** `retryDue` chargeait toutes les demandes `pending` et une erreur dans `attempt` faisait échouer toute la
  commande `workforce:signature-expire`.
- **Correctif** : filtre « échue » fait en SQL, au plus `RETRY_BATCH` (50) par passage (les plus anciennes d'abord) ; une
  erreur par demande est rapportée (`report`) et les autres continuent ; **sauf** une transaction perdue (interblocage,
  attente de verrou, connexion perdue) à l'intérieur d'une transaction englobante : relancée, jamais avalée.
- **Tests** : `test_r2_the_retry_pass_is_bounded_and_isolates_a_failing_request` (rouge avant : l'exception arrêtait tout),
  `test_r2_the_retry_pass_never_swallows_a_lost_transaction` (mutation « avaler » → rouge).

### Tests manquants ajoutés
| Exigence | Test | Preuve |
|---|---|---|
| appel HTTP hors transaction | `test_r2_the_provider_is_called_after_the_commit_never_inside_the_transaction` | retirer `->afterCommit()` → rouge |
| retirer `lockActiveSignatures` → rouge | `test_r2_amendment_cancel_locks_its_requests_before_the_contract_and_the_event_sequence` | mutation → rouge |
| pas de confirmation sans configuration | `test_r2_without_provider_configuration_…` | rouge avant correctif |
| tentative concurrente ne dégrade pas `confirmed` | `test_r2_a_concurrent_failed_attempt_…`, `test_r2_two_concurrent_confirmations_…` | rouges avant correctif |
| commande de réparation multi-sociétés + terminal exclu | `test_r2_the_repair_command_handles_several_companies_and_never_counts_a_terminal_request` | retirer `whereNotIn(TERMINAL)` → rouge (et test 11 du §5) |

### Exigences complémentaires de l'architecte (NO-GO levé sous condition des 7 réserves)
- **(a) Sécurité** : R2-5 traité comme correctif de sécurité, test d'isolation « ancien membre / ancien initiateur » ci-dessus.
- **(b) États prestataire explicites** : `metadata.provider_cancellation.reason` (exposé `provider_cancellation_reason`) —
  `not_required` + `internal_engine` | `sandbox` | `no_remote_envelope` (rien chez aucun prestataire) ; `pending` / `failed` +
  `provider_not_configured` | `provider_unavailable` | `provider_refused` (une enveloppe existe mais l'annulation n'a pas pu
  être exécutée). Le second cas n'est jamais `confirmed` ni `not_required`. Test : `test_r2_provider_state_distinguishes_not_needed_from_not_executable`
  (mutation : raison retirée → rouge).
- **(c) Transitions atomiques, monotones, idempotentes** : demande — transition sous verrou de ligne, annulation idempotente,
  états terminaux sans sortie (`TRANSITIONS`) ; état prestataire — écrit uniquement sous verrou après revérification,
  `confirmed` et `failed` jamais repris par une tentative automatique (seule la reprise RH explicite relance `failed`) ;
  événements tardifs — un webhook sur une demande terminée ne la modifie jamais (journalisé, ou no-op si rejeu), une tentative
  sur une demande non annulée ne fait rien. Tests : R2-3, R2-6, test 10 du §5, `…distinguishes…` (tentative après `failed`).
- **Filtrage central (sécurité)** : `LiveAudience::users()` (donc `channels()` / `user.{id}`) ne retient plus que les membres actuels non suspendus de la société de l'événement, pour tout événement Workforce (dont `employeeAudience(self)`) — test `test_r2_security_a_former_employee_account_receives_no_workforce_event` (rouge sur `LiveAudience` d'avant).

## 10. Round 3 — ordre canonique des verrous (NO-GO de la recette indépendante : interblocage MySQL 1213 reproduit)

- **Constat (vérifié)** : la recette a reproduit sur clone un 1213 entre la fin de collaboration de l'employé #4 et la
  création d'un avenant sur son contrat : `AmendmentService::create` verrouillait le contrat puis l'insertion de l'avenant
  prenait un verrou partagé (clé étrangère) sur l'employé ; `TerminateEmployeeUseCase` tenait employé + séquence puis mettait
  à jour le contrat. Même forme dans `DepartureService::schedule/correct`. Le round 2 n'avait ordonné que demandes ↔ séquence.
- **Ordre canonique unique** (`App\Modules\Workforce\Locking\WorkforceLockOrder`) :
  **employé → demandes de signature → (signataires) → contrats → avenants → séquence d'événements temps réel**.
  - création et transitions d'avenant (`create`, `apply`, `transition`, `cancel`, `cancelOpenForContract`) : employé d'abord ;
  - fin de collaboration, départ (`schedule`, `correct`, `applyFor`, passage quotidien), remplacement de contrat, abandon
    d'un contrat brouillon : `lockExitScope` — employé, toutes les demandes actives, contrats puis avenants ouverts,
    AVANT la sauvegarde de l'employé qui enregistre l'événement temps réel ;
  - cérémonie de signature, signature/refus par autorité serveur, webhook, annulation : employé du sujet, puis demande,
    signataire, puis contrat / avenant que la complétion écrira (`lockSubjectRows`), avant la sauvegarde de la demande ;
  - ouverture en libre-service : demande puis signataire (l'événement de preuve inséré prend un verrou FK sur la demande).
- `DepartureService::rehire` : la sortie passée non appliquée l'est désormais dans UNE transaction, ligne employé verrouillée.
- `WorkforceLive::emit` / `signatureChanged` : une `QueryException`/`PDOException` dans une transaction (transaction perdue)
  est relancée au lieu d'être avalée (même règle que COM-FIX `ProfileGrantedModules::rethrowIfTransactionLost`).
- **Tests** (`test_r3_*`, rouges sur le code du round 2, verts après) : trace d'ordre des verrous sur fin de collaboration,
  départ, création / annulation d'avenant, remplacement de contrat, complétion de cérémonie, ouverture libre-service
  (premier E < R < (S) < C < A < SEQ, aucune demande verrouillée pour la première fois après la séquence) ; transaction
  perdue dans la couche temps réel relancée. Ces tests prouvent l'ordre demandé par le code ; la preuve MySQL est la
  reproduction ci-dessous.
- **Preuve MySQL** : clone neuf marqué `leezr_recipe_dsr3` (reference-env.sh, fichier de mots de passe de fixture), mêmes
  scripts que la recette (A : fin de collaboration de #4 qui dort 4 s en tenant la séquence ; B : création d'avenant sur le
  contrat #4 lancée 1 s après). Avant : B `1213 Deadlock`. Après : B attend le verrou employé (3,0 s) puis reçoit le refus
  métier « Only an active principal contract can be amended » (contrat terminé par A) ; A `terminate OK`. Aucun 1213. Clone
  supprimé ensuite.
