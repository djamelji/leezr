# 04 — Tests, limites restantes, commits

## Tests automatisés P0 (tous verts)
| Fichier | Couvre |
|---|---|
| `P0PresenceEvaluatorTest` (7) | états le long d'un créneau (jamais « Terminé » sans pointage), retard / départ / sortie oubliée, tolérance issue de la politique, absence approuvée sans compteur, solde toujours contrôlé pour les congés payés (message FR), mode C, mode B, nuit traversant minuit + changement d'heure (nuit de 9 h), lieu dans un autre fuseau, API en heure murale + fuseau, journée coupée, deux périodes, présence pendant une absence |
| `P0PresenceIncidentEngineTest` (5) | cycle complet idempotent (2ᵉ passage = 0 écriture), rappel / alerte / absence / escalade **une seule fois**, responsable sans droit jamais alerté, réévaluation sur pointage / absence / annulation, décision jamais écrasée, verrou concurrent, rattrapage après interruption, jour d'activation (historique non réinterprété), isolation entre sociétés, simulation sans écriture, règles éditables + origine, horloge de recette refusée hors clone, créneau modifié suivi, créneau remplacé |
| `P0PresenceResolutionTest` (3) | boîte de travail par périmètre, demande → justification salarié (jamais de pointage écrit) → décision motivée → pointage via le flux existant, droits (salarié, hors périmètre, absence = `leave_approve`), type à compteur refusé, absence injustifiée sans conséquence, couverture constatée, remplacement proposé |
| `P0PresenceDownstreamTest` (2) | refus d'approbation (422 + incidents), qualification → approbation, aucune heure inventée, reporting, synthèse paie, feuille périmée (même seconde) → cycle refus / réouverture / régénération |

## Suites complètes (après le dernier changement de code produit)
| Suite | Résultat |
|---|---|
| PHPUnit complète (rejouée après ADR-905.1) | **5071 passés, 0 échec, 13 ignorés** (26 907 assertions, 480 s) |
| JS (unitaires) | 70 / 70 |
| Build | OK |
| E2E — 66 spécifications Workforce + smoke + UX4 | 187 tests en **4 fragments parallèles**, 1 clone neuf marqué + 1 serveur par fragment, **11 min**, aucune pause : 157 passés, 1 ignoré, 29 échecs → qualifiés ci-dessous |

### Qualification des 29 échecs E2E
| Échecs | Cause | Preuve | Verdict |
|---|---|---|---|
| 15 — `workforce-nav-e2-captures` (7), `workforce-nav-e2-recette` (8) | mot de passe `'password'` codé en dur dans la spec ; les comptes du clone ont le secret de recette (401) | corrigé (`FIXTURE_PASSWORD` des helpers) puis rejoué : **15 / 15 passés** | environnement de test, corrigé |
| 14 — `ux4-planning-time` (préremplissage du glisser), `workforce-contract` (2), `workforce-e3a-after` (2), `workforce-e3a-before`, `workforce-employee-lifecycle`, `workforce-lot4b3-copy`, `workforce-lot4b3b-undo`, `workforce-lotA-qualified-coverage`, `workforce-m1b-editor`, `workforce-wg1-forms`, `workforce-wg4b-operations` (2) | antérieurs au P0 | rejoués sur le commit **avant P0** (`b627a57b`, worktree + son propre build + clone neuf `leezr_audit_base0` **sans** la migration P0) : **les 14 mêmes échecs, mêmes messages** | **pré-existants**, aucune régression P0 ; hors périmètre (P0 strict) |

**Aucune régression P0 en E2E.** Les 14 échecs pré-existants restent ouverts (non corrigés : hors P0).

### Campagne fiable et reproductible (ADR-905.1)
La 1ʳᵉ campagne avait échoué en bloc (429, `Retry-After` ≈ 27 h) : l'horloge de recette avait daté les compteurs du
limiteur de connexion dans le cache **fichier partagé** de la machine. Désormais : cache du serveur de recette et des
commandes des specs **dans le clone** (`CACHE_STORE=database`), limiteur inchangé et actif (prouvé : 14 tentatives
restantes après un essai, 0 écriture dans le cache partagé, compteurs dans la table `cache` du clone) ; `RecipeClock`
refuse de s'appliquer sur le cache fichier partagé ; aucune écriture datée dans le futur dans le cache local pendant
toute la campagne. Rejouer : `make-clone.sh` ×4 → `migrate` + `system:sync` + `audit842-profiles.php` sur chaque clone →
`E2E_PORT=885i E2E_DB_DATABASE=… scripts/audit842-serve.sh` → `npx playwright test … --shard=i/4 --output=test-results/shardi`.

## Limites restantes (assumées, documentées)
- **Base de fuseaux divergente** : PHP (tzdata 2025.2) et Node donnent Casablanca UTC+1 le 24/11/2026 ; macOS / Chrome
  de la machine de recette donnent UTC+0. Le serveur et le navigateur peuvent donc différer d'une heure pour un **site**
  à Casablanca. Une mise à jour de la base de fuseaux de PHP (extension `timezonedb`) est à décider (opération serveur).
- **Pièce justificative** : la justification du salarié est un texte (et des heures proposées) ; le dépôt d'un fichier
  (arrêt de travail) n'est pas branché sur la chaîne antivirus dans ce lot.
- **Canaux** : notifications in-app uniquement (aucun canal externe simulé) ; « contacter » = demande de justification
  dans Leezr, pas d'appel ni de SMS.
- **Mode B** (déclaration journalière) : aucun incident de pointage ; une journée non déclarée suit le circuit des
  déclarations existant, pas le moteur d'incidents.
- **Sans code d'absence** pour « absence injustifiée » : signalé en préparation de paie comme donnée à compléter ;
  aucun code réglementaire inventé ; aucune retenue calculée.
- **Feuille périmée** : la régularisation impose le circuit existant refus → réouverture → régénération (pas de
  régénération automatique d'une feuille soumise).
- **Pointages historiques ouverts** : une régularisation peut être refusée par la règle de non-chevauchement tant qu'un
  ancien pointage reste ouvert (cas réel de la recette) — le message le dit, la correction existante le règle.
- **Couverture constatée** affichée dans la vue Jour et l'infobulle de la vue Semaine ; pas de carte dédiée.
- **Arrêt maladie** : le type existant est `is_paid = 1` dans les données FR — inchangé (aucune présomption ajoutée,
  aucune règle Market modifiée).
- Tablette : non recapturée dans ce lot (mobile et bureau, clair et sombre, oui).

## Commits locaux (aucun push)
`e8b7e66c` P0-A · `9b5f0c2b` P0-B · `61803384` P0-C · `800385f9` P0-D · `568a99d1` et `2634a95b` corrections trouvées
par la recette · `5a7dc028` tests complémentaires · commit de clôture (isolation de la campagne E2E ADR-905.1, documents, captures,
recette). Clones créés (aucun supprimé) : `leezr_audit_p0`, `leezr_audit_p0b` (recette), `leezr_recipe_p0e2e`,
`leezr_audit_p0e2e`, `leezr_audit_p0s1…s4` (fragments E2E), `leezr_audit_base0` (référence avant P0).
