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
  identique à la complétion de signature : pas d'inversion de verrous), `cancelOpenForContract` (avenant par avenant :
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
