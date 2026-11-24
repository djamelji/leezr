# Workforce 6.0 · 42 — Mise à niveau de `leezr.test` (GO local du 2026-11-24)

> Base locale `leezr` (MySQL 9.6.0, socket `/tmp/mysql.sock`, `APP_ENV=local`) · commit `0b983d23` · **aucun push, aucun déploiement, DEV / PROD non touchés**.

## Vérifications préalables (conformes au rapport RC)
Branche `dev` @ `0b983d23` (46 commits d'avance) ; base réelle `leezr` sur le serveur local (pas DEV / PROD, qui sont distants en MariaDB) ; exactement 3 migrations en attente ; fichiers hors commits inchangés ; script `scripts/recipe/upgrade-leezr-test.sh` présent.

## Sauvegarde et restauration
- Sauvegarde complète : `~/leezr-backups/leezr-test-rc-20261124T151729Z/leezr.sql` (230 tables, « Dump completed », SHA-256 vérifié) ; seconde sauvegarde du script juste avant l'écriture : `storage/app/upgrade-backups/leezr-20261124T151746Z.sql` (SHA-256 `6f6e8064…`).
- **Restauration prouvée** dans la base isolée `leezr_clone_restorecheck_rc` : comptages **et** sommes de contrôle des 26 tables sensibles identiques à l'original (conservée pour un éventuel retour).

## Mise à niveau (`--apply --i-have-go`)
- Migrations : `create_market_rule_proposals_table`, `add_receipt_to_workforce_expenses`, `widen_integration_sync_runs_status` — **0 en attente** ensuite.
- `system:sync` : 5 créations (4 droits Platform `view_markets`, `publish_market_rules`, `view_workforce_referentials`, `view_integrations` + sujet `workforce.request_decided`), 2 évolutions (libellés `work_schedule` / `work_mode`), **les 5 mêmes conflits qu'au lot 0 préservés** (rôles par défaut logistique ; 4 droits du rôle admin Platform).
- `notifications:check-topics` : **47 déclarés, 47 installés**.
- Droits : les 4 nouveaux droits existent et ne sont attribués à **aucun** rôle ; permissions de chaque rôle Platform **inchangées** (20 rôles comparés).
- Antivirus : aucun moteur (`documents:scanner-check` → none) → justificatifs **indisponibles** (`receipts_available=false`), contrôle non contourné.

## Intégrité (avant / après, comptages + CHECKSUM TABLE)
Identiques : sociétés, adhésions, salariés, contrats, avenants, pointages, pauses, demandes de congé, registre, soldes, feuilles et lignes, paie (runs, calculs, lignes, cumuls, surcharges), notes de frais, créneaux, rôles et permissions Company et Platform, liens rôle-utilisateur, utilisateurs. Pointages n° 27, 1243, 1258 inchangés.
**Seule différence** : `platform_users` — 3 comptes seedés (admin@, dev@, prod@leezr.com) dont `PlatformSeeder` réécrit le mot de passe **en environnement local** à chaque `system:sync` ; le mot de passe effectif était **déjà** la valeur publique de développement (vérifié sur la copie restaurée, aucun hash affiché) → nouveau sel, **aucun changement d'identifiant**. Comportement antérieur à la RC (déjà survenu au lot 0).

## Recette navigateur sur le vrai `leezr.test` (lecture seule, Europe/Paris)
| Surface | Pages ouvertes | Résultat |
|---|---|---|
| Company (propriétaire) | accueil, Vue RH, Personnes (**59 personnes**), fiche collaborateur, contrats, planning Semaine / Jour / Mois (**52 collaborateurs** en mode Tous, 14 sans contrat), temps, congés, demandes, communication & reporting, paie, réglages | rendu, 0 débordement, 0 erreur JS produit |
| Employee (téléphone, clair et sombre) | accueil, Mon activité (mode A, périodes), documents, signatures, notifications | 0 débordement, 0 erreur, 0 4xx/5xx |
| Platform | — | **non vérifiée sur `leezr.test`** : aucun compte Platform autorisé utilisable sans manipuler le mot de passe du compte n° 1 ni créer un compte privilégié (interdit) ; vérifiée sur la copie mise à niveau `leezr_audit_rc` (recette RC) |

Technique : aucune requête SSE (`REALTIME_DRIVER=null`, polling), aucune écriture métier (seule requête non-GET : lecture de données de widgets en POST), journal Laravel = 4 connexions auditées, **0 erreur, 0 erreur SQL**. Une 404 isolée vue une fois (ressource non identifiée) ne s'est pas reproduite. Défaut mineur antérieur : textes « Select … » non traduits dans deux listes de la fiche.

## Verdict local
**GO pour préparer DEV**, avec une **condition bloquante nouvelle** : vérifier sur DEV que `APP_ENV` n'est **pas** `local` / `testing` — sinon chaque `system:sync` de déploiement remet admin@, dev@ et prod@leezr.com au mot de passe public de développement (cohérent avec les comptes DEV au mot de passe public constatés le 19/11). Aucun push ni déploiement sans GO.
