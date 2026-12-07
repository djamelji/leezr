# Préparation de la mise en production — après ADR-946 (2026-12-07)

État : **prêt à promouvoir, en attente de GO**. Aucun push `main`, aucun déploiement PROD, aucune validation juridique.

Release figée : tag local `release-946-rc` (non poussé) sur `2156ed16` = 33 commits de code (jusqu'à `7a8a1d78`) + 1 commit de documentation, au-dessus de `main` `f9cbf511`. `.github/`, `deploy/`, `scripts/`, `composer.lock`, `package.json` et `pnpm-lock.yaml` identiques à `main` : la promotion ne change ni le pipeline ni les dépendances.

| | DEV (`7a8a1d78`) | PROD (`f9cbf511`, déployé le 05/12) |
|---|---|---|
| Commits à promouvoir | — | 33 (`main..dev`) |
| Migrations en attente | 0 (387 jouées) | 5, additives (voir §4) |
| Conventions KALI | 286 importées (inactives, aucune règle) | non importées |
| Règles de sortie (7) | importées « à revoir », 0 validée | absentes |
| Relecteur juridique désigné | 0 | 0 |
| Modèles de sortie (3) | présents | installés par `system:sync` au déploiement |
| File d'attente | worker `default` + `ai` actifs, 0 job, 0 échec | worker `default` actif (constaté) |

## 1. Incident des trois identifiants

Accès concernés : les deux comptes du panneau ISPConfig et la boîte d'envoi Platform (réglages SMTP Platform de DEV et de PROD). Aucune valeur dans le dépôt, son historique, les artefacts, les journaux serveur ou les historiques shell ; transcription de session expurgée. **Rotation par l'administrateur uniquement.**

Après rotation :
1. Mettre à jour le mot de passe de la boîte dans Platform › E-mail › Réglages, **sur DEV et sur PROD** (stocké chiffré ; rien à changer dans `.env`).
2. DEV : `bash docs/bmad/release-946/dev-smtp-check.sh` → attendu `smtp: OK`, `failed=0` (référence avant rotation, 07/12 : OK). Puis envoi réel : `… --send <adresse autorisée>` → `message_id` et statut du journal ; vérifier la réception et SPF / DKIM / DMARC (« Afficher l'original »). Une adresse hors liste d'autorisation est refusée avant tout envoi (testé).
3. PROD : Platform › E-mail › Réglages › « Tester la connexion » (poignée de main SMTP authentifiée, aucun message), puis Platform › E-mail › Santé › « Envoyer un test » vers ton adresse (envoi réel, journalisé), puis « Tester l'IMAP » si la boîte de réception est utilisée. L'accès Platform PROD se rouvre par « mot de passe oublié » (ADR-934.9).
4. ISPConfig : connexion au panneau avec chacun des deux comptes.
5. Supprimer ensuite le fichier temporaire de l'ancienne session (chemin donné dans le rapport ADR-946).

## 2. Invitations de recette DEV (salarié + manager sans rémunération)

Mécanisme normal : invitation par e-mail (`employees/{id}/access`, file `default`), acceptation par le destinataire qui choisit lui-même son mot de passe. Aucun jeton lu.

Prérequis : **deux adresses distinctes que tu reçois**. La liste d'autorisation DEV n'accepte que des adresses exactes (pas d'alias `+`, pas de domaine) ; elle contient aujourd'hui une seule adresse.

1. `bash docs/bmad/release-946/dev-allowlist.sh add <adresse-salarié> <adresse-manager>` — sauvegarde de `.env` (600), ajout sans retirer l'existant, `config:cache`, affiche seulement le nombre d'entrées. Retour arrière : `… rollback`.
2. `node docs/bmad/release-946/dev-recipe-invitations.mjs <scratchpad> prepare` — lecture seule (déjà joué : rien d'écrit).
3. `… send <adresse-salarié> <adresse-manager>` — société de recette 5 uniquement : crée le rôle « Manager sans paie (recette 946) » (`workforce.view`, `workforce.view_all`, `workforce.manage`, `members.view` ; sans `payroll_prepare/validate/export`), embauche « Marc R946 », invite Rita (fiche 13) et Marc.
4. Après acceptation : départ de Rita (accès personnel conservé jusqu'à une date) → contrôle de l'accès limité ; connexion de Marc → contrôle écran **et API** qu'aucun montant ni pièce confidentielle n'est accessible.

## 3. Revue des sept règles par un relecteur indépendant

Les 7 versions (DEV : ids 38 à 44) ont été importées par le compte Platform du propriétaire : **ce compte ne peut pas les relire** (refus serveur, ADR-946). Le relecteur doit être une autre personne.

1. Platform › Gestion des accès › Rôles : créer « Relecteur juridique » avec le seul lot **Legal reviewer** (`view_markets`, `review_market_rules_legal`). Ne pas l'ajouter à un rôle existant.
2. Platform › Gestion des accès › Utilisateurs : inviter la personne (e-mail ; sur DEV, son adresse doit d'abord être ajoutée à la liste d'autorisation, §2.1) avec ce seul rôle.
3. Le relecteur ouvre Platform › Marchés › France › Règles, filtre « à revoir », et pour chaque version voit : date d'effet, portée, auteur (« importée par … »), articles officiels avec date de version, extrait et lien Légifrance, conditions, exceptions, contrôles.
4. Décision par version : « validée » (case « source vérifiée » obligatoire + note) ou « modifications demandées ». Chaque décision est tracée ; une valeur modifiée plus tard redevient « à revoir ».
5. Sur PROD : import d'abord (§5, import contrôlé), puis même parcours.

## 4. Différences DEV / PROD et effets de la promotion

Migrations (toutes additives ou bornées) :
- `000017` table `jobdomain_convention_associations` + colonnes de justification sur `companies` ; reprise des références de convention existantes (insert ignoré si déjà présent).
- `000018` retire les 3 règles **fictives** de test de l'IDCC 3248 **seulement si jamais validées**, et désactive l'IDCC 3248 s'il n'est utilisé par aucune société, établissement ou contrat. Aucun choix confirmé touché.
- `000019`, `000020`, `000030` : tables du décompte de sortie, des documents de sortie, colonne de confirmation de paiement.

Données système : `system:sync` installe les 3 modèles de sortie et ne réécrit aucune configuration administrée dans Platform (conflits seulement signalés dans le rapport JSON, ADR-832). `ConventionCollectiveSeeder` (données fictives) n'est plus appelé.

Non transportés par le déploiement (volontairement) : conventions KALI, règles du Code du travail, associations métier/NAF, désignation du relecteur, liste d'autorisation (ignorée en production).

Configuration : `MAIL_RECIPIENT_ALLOWLIST` sans effet en production ; aucune autre variable nouvelle.

## 5. Mise en production (pipeline GitHub Actions existant)

**Déclencheur** : push sur `main` (fast-forward `main ← dev`) → `deploy.yml` → `deploy_release.sh` (production). Sur GO uniquement.

Opérations automatiques, dans l'ordre :
1. build de l'artefact (sans `tests/` ni `storage/`), dépaquetage, liaison du `.env` et du stockage partagés ;
2. `deploy:preflight` (lecture seule) — refuse un environnement inattendu, `APP_DEBUG`, une base non conforme ou un compte à mot de passe public ; en cas de refus, la nouvelle release est supprimée, rien n'est modifié ;
3. **sauvegarde vérifiée** de la base (gzip testé, structure et marqueur de fin contrôlés) — échec ⇒ arrêt avant migration ;
4. pré-contrôle des doublons de périodes de feuilles de temps ;
5. `migrate --force` (5 migrations), `system:sync` (rapport JSON), workers, `optimize` ;
6. contrôle de santé **avant** bascule, puis bascule atomique du lien `current`.

Importations contrôlées, après le déploiement, chacune sur GO distinct :
- conventions KALI : même procédure que DEV (ADR-938.1) — sauvegarde des tables convention / métier / société / établissement / contrat, simulation dans une transaction annulée, application, rejeu idempotent ;
- règles du Code du travail : Platform › Marchés › France › Règles › Import — simulation obligatoire, sélection des 7 règles, sauvegarde JSON des versions, import « à revoir » uniquement ; l'opérateur qui importe ne pourra pas relire.

Retour arrière :
- code : `deploy/rollback.sh <app_path> 20261205231517_f9cbf51` — **toujours avec la cible explicite** : sans cible, le script prend la release la plus récente autre que `current` ; le dossier PROD contient aussi `20261205230611_2d6c06b` (déploiement échoué du 05/12, à purger par l'administrateur). Bascule du lien seulement ; ne touche ni la base ni `.env` ;
- base : les 5 migrations sont additives — l'ancien code les ignore ; en dernier recours, restauration de la sauvegarde vérifiée de l'étape 3 (`shared/backups`) ;
- imports : sauvegarde propre à chaque import (§5).

Contrôles après déploiement :
- `/up` 200 ; journal : `PREFLIGHT OK`, `Backup vérifié: pre-deploy_…` (référence 05/12 : 6.2M), 5 migrations `DONE` ; `system:sync` : les **7 conflits connus** du 05/12 (3 `jobdomains:logistique`, 2 `notification_topics:billing.payment_received`, 2 `field_definitions` work_schedule / work_mode) et **aucun nouveau** ;
- `migrate:status` : 0 en attente ; 3 modèles de sortie présents ; 0 règle validée ; 0 relecteur ;
- connexion Platform, « Tester la connexion » SMTP (§1) ;
- une fiche salarié, la liste des anciens collaborateurs, l'écran de départ en lecture ; aucune écriture de données métier par l'opérateur ;
- files : 0 job échoué après 15 minutes.

## Contrôles préalables non destructifs (07/12, GO)

- **Répétition sur une réplique locale de l'état PROD** (code `main`, base neuve : 382 migrations + `system:sync`, aucun conflit) : `migrate --pretend` du code `dev` = 19 instructions, uniquement créations / ajouts (aucun `DELETE`, `UPDATE`, `DROP`) ; migration réelle 5 × `DONE` (≈ 240 ms) ; `system:sync` sans conflit ; le reçu pour solde reçoit le paragraphe conditionnel d'ADR-944, les deux autres modèles inchangés ; rejeu : rien à migrer, aucun conflit (idempotent). Réplique supprimée ensuite.
- **Retour arrière répété** : le code `main` sur le schéma migré démarre, `/up` 200, API protégée 401, 1 181 routes, rien à migrer — l'ancien code ignore les nouvelles tables.
- **Sauvegardes du pipeline** : DEV — une sauvegarde vérifiée par déploiement (≈ 4 Mo, propriétaire root, illisible par le compte web : protégée), rétention 10 ; PROD — dernier déploiement : `PREFLIGHT OK` puis `Backup vérifié` (6.2M) avant migration. Le contenu des sauvegardes PROD n'est pas lisible depuis DEV (attendu).
- **Releases disponibles pour retour arrière** : PROD `f9cbf51` (courante), `2d6c06b` (échouée, à ne jamais cibler), `7d49e78`.
- Non vérifiable sans accès PROD : l'état des données PROD depuis le 05/12 (lecture seule faite en ADR-934.11) — le pipeline le contrôle lui-même (preflight + sauvegarde vérifiée) avant toute migration.

## Reste à décider par toi
1. Rotation des trois accès, puis contrôles §1.
2. Deux adresses de recette pour §2.
3. La personne relectrice et sa désignation (§3).
4. GO de promotion `main`, puis GO séparés pour l'import KALI PROD et l'import des 7 règles PROD.
