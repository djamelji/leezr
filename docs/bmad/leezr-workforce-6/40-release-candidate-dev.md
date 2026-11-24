# Workforce 6.0 · 40 — Release Candidate : dossier de préparation DEV

> 2026-11-24 · branche `dev` locale · **rien n'est poussé, déployé ni migré sur `leezr`, DEV ou PROD**. Recettes
> sur clones locaux marqués (MySQL) et sur une instance **MariaDB 11.8.10 isolée** (données dans le scratchpad,
> port 3407 local) — même version majeure que DEV.

## 1. Commits de la Release Candidate

`origin/dev..dev` = **46 commits** (45 + le commit RC), tous Workforce 6.0 (ADR-865 → 898 + RC), aucun commit d'un
autre chantier ; branche à jour avec `origin/dev` (0 en retard) ; aucune fusion vers `main`.

| Groupe | Commits | Contenu |
|---|---|---|
| Plan | 96455af5, de94d32a, 282a05e1, 6fa7b455 | ADR-865 (plan directeur, rév. 1-3) |
| Phases 0 → 7 | 1e521af7 … d45e7759 | ADR-866 (SSRF, tenant) → 873 (frais, communication, reporting) |
| Corrections UX 1 → 8 + recette | ccb26f54 … b7a0acce, 32a3356c | ADR-874 → 888 |
| Lots 0 → 7 | 10dce157 … fc8446cb | ADR-889 → 898 |
| RC | (ce commit) | migration d'élargissement, garde Market, contrôle antivirus, procédure de mise à niveau, fiches |

**Dépendances** : chronologiques, à livrer en bloc (les migrations 2026_12_21 → 30 s'enchaînent ; le lot 0 fixe la
barrière de mise à niveau progressive dont dépendent les écrans historiques).

**Hors commits (volontairement)** : `CLAUDE.md`, `components.d.ts`, `typed-router.d.ts` (générés), 119 captures
historiques modifiées (`ux2-777`, `ux4-779`, `adr795`, `m7-lot4`), `DMS-ARCHITECTURE.md`, archive d'audit, captures
`people864` — préservés, non commités.

## 2. Migrations nécessaires

| Migration | Nature | `leezr` | DEV |
|---|---|---|---|
| 2026_12_21_000001 … 2026_12_27_000001 (8) | créations / colonnes additives (avenants, unicité du contrat courant, cœur temps réel, échanges, politiques de temps, API, IA, extensions) | appliquées (lot 0) | **à appliquer** |
| 2026_12_28_000001 `create_market_rule_proposals_table` | création | en attente | à appliquer |
| 2026_12_29_000001 `add_receipt_to_workforce_expenses` | colonnes nullables | en attente | à appliquer |
| 2026_12_30_000001 `widen_integration_sync_runs_status` (**RC, correction critique**) | `varchar(14)` → `varchar(30)` | en attente | à appliquer |

Puis `system:sync` (droits `view_markets`, `publish_market_rules`, `view_workforce_referentials`, `view_integrations`,
sujet `workforce.request_decided`, libellés) et `notifications:check-topics`.

**Procédure locale contrôlée** : `scripts/recipe/upgrade-leezr-test.sh` — `plan` (lecture seule), `--rehearse=<clone>`
(clone neuf de `leezr` mis à niveau), `--apply --i-have-go` (refusé sans le drapeau ; sauvegarde `mysqldump` vérifiée
puis mise à niveau). Chaque étape s'arrête à la première erreur et compare les comptages métier avant / après.
Répétition `leezr_recipe_rc` : migrations OK, `system:sync` 5 créations / 2 évolutions / 5 conflits préservés,
**47 / 47 sujets installés**, comptages identiques.

## 3. Résultats MariaDB 11.8.10 (instance isolée)

| Essai | Résultat |
|---|---|
| A. Base vide : **366 migrations** | toutes `DONE` ; `system:sync` 211 créations ; 47 / 47 sujets |
| B. Données `leezr` importées (dump MySQL 9 → MariaDB sans transformation) ; les 8 migrations RC **défaites puis rejouées** | `down()` OK (réversibles), 10 + 1 rejouées ; `system:sync` 5 / 2 / 5 ; 47 / 47 ; **données métier identiques** (utilisateurs, sociétés, salariés, pointages, congés, registre, contrats, créneaux, feuilles, notifications) |
| C. **Copie des données DEV** (clone `leezr_clone_devremote_20261119`, 348 migrations) | **18 migrations** appliquées (5.0 + RC) ; `system:sync` 25 créations / 4 conflits préservés ; 47 / 47 ; données identiques |
| D. **107 tests Workforce 6.0** (ADR-866 → 898, congés) **contre MariaDB** | **0 erreur** après correction (voir §3.1) |
| E. Application servie sur MariaDB : 16 endpoints RH, 7 endpoints salarié, 10 pages | 200 (sauf appels mal paramétrés de la recette : `anomalies` sans dates 422, liste `connections` inexistante 405) ; frais 201 ; chevauchement 422 ; autre société 403 ; **0 erreur 5xx**, 0 erreur JS |
| Contraintes | index uniques RC présents ; **unicité du contrat courant** (colonne générée virtuelle) : un second contrat courant est **refusé** (1062) |

### 3.1 Écarts trouvés

1. **Défaut produit (corrigé, migration RC)** : `integration_sync_runs.status` = `varchar(14)` alors que
   `awaiting_confirmation` = 21 caractères → sur MySQL / MariaDB stricts, le **garde-fou de volume** du connecteur
   (un CSV qui modifierait > 20 % des liens) répondait **500**. SQLite (tests) ne contrôle pas la longueur, d'où son
   invisibilité. Élargissement à 30, sans changement de valeur.
2. **Fixtures de test** : 2 classes créaient des adhésions non-propriétaires sans rôle, refusées par le trigger
   MySQL / MariaDB (absent de SQLite) ; fixtures rendues valides (le code produit crée toujours un rôle).
3. Attendus : dump MySQL 9 importé tel quel ; `json` ↔ `longtext` côté MariaDB (déjà constaté le 19/11, sans effet).
4. Le pilote Laravel utilisé sur DEV (`mysql` ou `mariadb`) n'a pas été lu (aucune intervention sur DEV) ; la recette
   a utilisé `mysql` vers MariaDB.

## 4. Résultats PHP, JS, E2E, build (dernière exécution, après toutes les corrections RC)

| Suite | Résultat |
|---|---|
| PHP complet (SQLite) | **5 050 réussis, 0 échec, 13 ignorés** (ignorés historiques : environnement / prérequis absents, inchangés) |
| PHP Workforce 6.0 contre **MariaDB 11.8** | **108 tests, 0 erreur** (76 avertissements de dépréciation PHPUnit, sans effet) |
| JS (`pnpm test:js`) | **70 / 70** |
| E2E clone de recette (20 specs : planning, contrats, personnes, libre-service, portail, premier jour, pointage, pauses, compteur, congés ×3, isolation, droits, réglages, ux4, e3r-r4, Platform ×3) | **54 réussis, 2 ignorés, 0 échec** ; les 2 ignorés (précondition de données réutilisées, compte Platform local) **réussis** sur le clone d'audit neuf |
| E2E anciennement ignorés (11) | **11 / 11 réussis** (§5) |
| Build | vert |
| Captures de référence suivies | inchangées |

Correction pendant la RC (suite complète) : la garde Market bloquait aussi la France dans les tests (critère « règles datées en base » trop fragile) et les sociétés sans Market ; critère ramené au référentiel de congés propre, Market absent = Market par défaut.

## 5. Tests anciennement ignorés (11)

| Test(s) | Cause | Critique ? | Exécution |
|---|---|---|---|
| `audit842-cockpit855-recipe` (5) | exige `AUDIT_PASSWORD_FILE` (comptes d'audit) | oui (accueil Platform / cockpit, droits) | clone marqué `leezr_audit_rc` (copie de `leezr` mise à niveau RC) + `scripts/audit842-profiles.php` (mot de passe d'audit généré, hors dépôt) → **5 / 5** |
| `audit842-m5-recipe` (5) | idem + société fictive 106 de l'audit 4.2 | oui (facturation Platform, gouvernance des droits) | copie marquée `leezr_audit_rc842` du clone d'audit 4.2, mise à niveau RC → **5 / 5** après correction de l'outillage (`audit842-profiles.php` ne remettait pas le mot de passe d'audit d'un opérateur `creator842` existant) |
| `e3r-r4 › Platform : pas de débordement mobile` (1) | pas de compte Platform local | non (affichage) | même clone d'audit → **réussi** |

Aucun secret dans le dépôt ni les rapports : mots de passe générés dans des fichiers locaux du scratchpad.

## 6. Antivirus (ClamAV)

| Élément | État |
|---|---|
| Adaptateur ClamAV (`INSTREAM`, socket unix / tcp) | **présent** ; **non testé contre un vrai démon** (ClamAV absent de ce poste, non installé sans accord) |
| Chaîne quarantaine → analyse → conservation / refus | **testée en simulation** (moteur simulé, interdit en production par le code) |
| Sans moteur (défaut) | justificatifs et dépôts de recrue **indisponibles et annoncés** (aucun fichier accepté non analysé) |
| Moteur configuré mais injoignable | refus (fail-closed) — vérifié |
| Contrôle d'exploitation | **`php artisan documents:scanner-check`** (RC) : fichier sain → `clean`, EICAR → `infected` ; code de sortie 0 seulement si les deux verdicts sont justes ; indique si le moteur est réel, simulé ou absent |

Préparation DEV : `apt install clamav-daemon`, `freshclam`, `DOCUMENT_SCANNER=clamav`, `CLAMAV_SOCKET=unix:///var/run/clamav/clamd.ctl`, droits du socket pour l'utilisateur PHP, puis `documents:scanner-check` = 0. Sinon : justificatifs « indisponibles » assumés.

## 7. État des intégrations

| Intégration | État |
|---|---|
| Comptes de service, scopes, API v1, idempotence, OpenAPI, journal, révocation | **disponible**, testé (client machine réel, sans navigateur) |
| Webhooks sortants (HMAC, SSRF, reprise, dead letter) | **testé en simulation** (couche HTTP simulée) ; refus SSRF testé réellement ; **aucun destinataire Internet réel** |
| Notifications in-app / e-mail | **disponible** ; e-mail testé avec Mailpit local |
| Export de paie (fichier de variables) | **disponible**, testé (`RECETTE-BOB;2026-11;11,92;0,00;0;;23,50`) |
| Signature interne (PAdES, AC de DEV) | **disponible**, testée (lots M6 / 4) ; **non qualifiée eIDAS** |
| Signature externe, recommandé qualifié, SMS, WhatsApp, ADP / Silae / PayFit, SFTP | **indisponibles** (non configurés / non livrés / accès partenaire), affichés comme tels |
| IA | code disponible, **non configurée** (aucun fournisseur joignable, aucun appel) |
| Antivirus | voir §6 |

## 8. Risques par Market

| Market | État | Mesure RC |
|---|---|---|
| FR | règles datées (36 sur `leezr`, 11 sur la copie DEV), référentiel de congés propre | inchangé |
| **GB** | actif, proposé à l'inscription, **0 règle Workforce, types de congés FR réutilisés** ; 0 société (`leezr` et copie DEV) | **`WorkforceMarketReadiness`** : aucune **nouvelle** activation Workforce pour une société d'un Market non prêt (activation explicite 422 `market_not_ready`, modules par défaut du métier filtrés à la création) ; activations existantes **jamais retirées** ; Market non désactivé ; Platform › Référentiels affiche la même règle ; aucune règle juridique inventée — critère : le produit porte un **référentiel de congés propre** au Market (FR aujourd'hui) ; débloquer GB = livrer et valider son référentiel (et ses règles datées) ; une société sans Market suit le Market par défaut (jamais bloquée par omission) |
| Autres | aucun autre Market (`leezr`, copie DEV) | — |

## 9. Fonctions partielles ou indisponibles

Voir doc 39 §5 : absences du reporting par mois de début ; reports de congés paramétrés non appliqués (**fiche de
décision : doc 41**) ; plafond de solde non appliqué ; OCR, recommandé qualifié, SMS / WhatsApp, push / hors ligne,
SFTP / OAuth / SSO, connecteurs nommés, génération de planning par IA, ciblage par site, édition des référentiels codés.

## 10. Procédure de déploiement DEV (à exécuter seulement sur GO)

1. **Avant** : vérifier qu'aucun webhook GitHub n'est actif (supprimé le 20/11, à revérifier) ; **sauvegarde manuelle de la base DEV** (la branche DEV de `deploy_release.sh` ne sauvegarde pas avant `migrate`) : `mysqldump --single-transaction … c1leezrdev`, somme SHA-256, contrôle « Dump completed » ; noter la release courante (`readlink current`).
2. Push de `dev` (46 commits) → GitHub Actions → `deploy_release.sh` : build, `migrate --force` (11 migrations attendues), `leezr:dev-bootstrap`, `system:sync`, **`notifications:check-topics` (arrêt si un sujet manque)**, bascule atomique.
3. Après : `php artisan migrate:status` (0 en attente), `notifications:check-topics` (47 / 47), `documents:scanner-check` (0 si ClamAV, sinon justificatifs indisponibles assumés), journal `system-sync-*.json` (conflits = réglages préservés).
4. Comptes de recette DEV : jamais les comptes au mot de passe public (OP-2 / ADR-852 ouverts) ; créer des opérateurs Platform limités et des comptes société de recette dédiés.

## 11. Procédure de rollback

- **Code** : `deploy/rollback.sh <release précédente>` — **toujours avec une cible explicite** (sans cible, le script peut choisir une release incomplète, piège du 19/11).
- **Base** : les 11 migrations sont additives et réversibles (`down()` prouvés sur MariaDB) ; l'ancien code ignore les nouvelles tables et colonnes → **rollback du code seul suffisant** dans le cas nominal. Retour complet : restauration de la sauvegarde de l'étape 1 (perte des écritures faites après le déploiement).
- `system:sync` n'écrase aucun réglage administré ; les droits ajoutés restent sans effet pour l'ancien code.

## 12. Recette prévue sur DEV

Rejouer sur DEV, avec comptes de recette DEV : parcours transverses du doc 39 §3 ; Platform (règles Market proposée / validée par deux opérateurs, référentiels, intégrations, notifications 47 / 47) ; Company (accueil, Vue RH, personnes, contrats / avenants, planning, pointage multi-périodes, congés, demandes, reporting, export de paie, API) ; Employee (téléphone, clair / sombre, pointage, congé + décision motivée, documents, signature, notifications) ; isolation entre sociétés ; fuseau Europe/Paris ; console et réseau.

## 13. Conditions bloquantes pour PROD

1. Arbitrage des reports de congés (doc 41) ⚖️.
2. Antivirus réel prouvé (`documents:scanner-check` = 0 avec ClamAV) ou justificatifs explicitement désactivés.
3. Recette DEV complète validée (§12).
4. Comptes au mot de passe public neutralisés (OP-2bis, ADR-852) et procédure de déploiement PROD avec sauvegarde vérifiée.
5. Décision GB (validation juridique ou maintien de la garde).
6. Prestataires externes : aucun avant contrat et validation juridique.
7. Aucune conformité paie / DSN revendiquée.

## 14. Verdicts

| Question | Verdict |
|---|---|
| Consolidation Git | **GO** |
| Déploiement DEV | **GO conditionnel** (§10 : GO explicite, sauvegarde DEV manuelle, webhook vérifié, ClamAV ou justificatifs indisponibles assumés) |
| PROD | **NO-GO** (§13) |
