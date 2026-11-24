# Workforce 6.0 · 44 — Security remediation gate : accès exposés, rotation, préflight avant push

> 2026-11-24 · préparation seulement : **aucune connexion distante, aucune rotation, aucune migration, aucune
> modification de configuration serveur, aucun push, aucun déploiement**. Aucun secret, hash, clé privée ni adresse
> de serveur dans ce document. Sources : dépôt local, API GitHub en lecture, documents ADR-663 / ADR-833 / OP-2, notes
> d'exploitation (lues en masquant les lignes sensibles).

## 1. Risques confirmés et éléments non vérifiés

| # | Constat | Statut |
|---|---|---|
| S1 | Mot de passe SSH commun (comptes de déploiement DEV `jliouidevleezr`, PROD `jliouiprodleezr`, administrateur ISPConfig) publié dans l'historique d'un **dépôt GitHub public** depuis 2026-04-19 (6 fichiers de documentation, caviardés dans HEAD, toujours présents dans l'historique — ADR-663) | **confirmé** (exposition) |
| S2 | Le mot de passe du compte PROD `jliouiprodleezr` a été changé par le propriétaire le 2026-11-20 | **déclaré** (notes) — refus de l'ancien mot de passe **non vérifié** |
| S3 | Compte DEV et administrateur ISPConfig : mot de passe exposé **probablement encore actif** (connexion DEV réussie le 19/11) | **non vérifié** depuis |
| S4 | Authentification SSH par mot de passe réactivée par un fichier `sshd_config.d` malgré `PasswordAuthentication no` | constaté le 20/11, **non vérifié** depuis |
| S5 | CI : **une seule** clé (`VPS_SSH_KEY`) et **un seul** utilisateur (`VPS_USER`) pour `dev` **et** `main` ; `VPS_HOST` unique (DEV et PROD sur le **même serveur**) ; secrets créés le 2026-02-18, **jamais tournés** ; aucune clé de déploiement de dépôt ; aucun environnement GitHub protégé | **confirmé** (API GitHub, noms seulement) |
| S6 | 2 clés SSH non identifiées sur le compte DEV (`ED25519 SHA256:yltpSJSk…`, `RSA-3072 SHA256:xHJj8Bke…`) | constaté le 20/11, à qualifier |
| S7 | Une clé dédiée à l'agent pour le **seul** compte DEV existe sur ce poste (créée le 22/11, `ED25519 SHA256:Z2O+yniH…`, alias `leezr-dev`) — **non utilisée** dans ce mandat | confirmé (local) |
| S8 | Copies locales du mot de passe exposé : `.claude/settings.local.json` (95 commandes `sshpass` en clair ; jamais versionné, exclu par l'ignore global) et 6 fichiers de notes locales | **confirmé** (comptages seulement) |
| S9 | Autres secrets dans l'historique (balayage complet, valeurs non affichées) : **une clé Stripe de test** (`PaymentModuleSeeder.php`, ajoutée 2026-03-09, retirée 2026-11-08) ; **aucune** clé privée, clé `live`, jeton GitHub / AWS / Anthropic, `APP_KEY`, mot de passe de base ou de messagerie | confirmé |
| S10 | Comptes applicatifs DEV au mot de passe public : `admin@leezr.com` (Platform) + 5 comptes de démonstration (copie DEV du 19/11) ; PROD : OP-2bis non appliqué | ADR-900 ; DEV actuel **non vérifié** |
| S11 | Le déploiement modifiait des éléments partagés avec la version active (paquets système `sudo`, `.env` partagé) **avant** le préflight ; un préflight refusé laissait une release inachevée | **corrigé localement** (§6) |

## 2. Accès exposés à traiter

1. Compte SSH DEV `jliouidevleezr` (mot de passe).
2. Compte SSH PROD `jliouiprodleezr` (vérifier que l'ancien mot de passe est refusé).
3. Administrateur ISPConfig (panneau — contrôle de tous les sites du serveur).
4. Authentification SSH par mot de passe sur le serveur (S4).
5. Clé CI unique DEV + PROD (S5) et clés DEV non identifiées (S6).
6. Clé Stripe de test publiée (S9).
7. Comptes applicatifs DEV exposés (S10, procédure ADR-900 §7) ; PROD (OP-2bis, séparé).
8. Copies locales du secret (S8), après rotation.

## 3. Ordre de rotation proposé (jamais deux accès coupés en même temps)

| Étape | Action (par le propriétaire / administrateur root, hors session de l'agent) | Vérification avant de continuer |
|---|---|---|
| R0 | **Canal de secours** : vérifier l'accès console / rescue de l'hébergeur et une clé root fonctionnelle ; garder une session root ouverte pendant toute la séquence | connexion root par clé OK |
| R1 | Sauvegardes vérifiées (§7) | empreintes + « Dump completed » |
| R2 | **DEV** : nouveau mot de passe fort pour `jliouidevleezr` (jamais saisi dans une session de l'agent) ; identifier S6, retirer les clés inconnues | ancien mot de passe **refusé** ; clé agent DEV + clé CI **acceptées** ; site DEV répond |
| R3 | **PROD** : confirmer que l'ancien mot de passe de `jliouiprodleezr` est refusé (sinon le changer) | refus de l'ancien ; clé CI acceptée ; `leezr.com/up` = 200 |
| R4 | **ISPConfig** : nouveau mot de passe administrateur (panneau), 2FA du panneau si disponible | connexion panneau avec le nouveau ; ancien refusé |
| R5 | **SSH** : `PasswordAuthentication no` + `KbdInteractiveAuthentication no` dans le fichier `sshd_config.d` fautif ; `sshd -t` ; reload, session root ouverte | connexion par mot de passe refusée **pour tous** ; clés acceptées |
| R6 | **CI** : deux paires de clés **distinctes** (DEV, PROD) ; environnements GitHub `dev` / `production` (secrets séparés, protection « reviewers » sur `production`) ; ajout des nouvelles clés publiques, workflow adapté (commit local à pousser plus tard) ; retrait de l'ancienne clé **après** un run réussi de chaque environnement | run DEV puis run PROD réussis avec les nouvelles clés ; ancienne clé refusée |
| R7 | Stripe : régénérer la clé de **test** publiée (tableau de bord) | ancienne clé refusée par l'API Stripe |
| R8 | Comptes applicatifs DEV (ADR-900 §7) : propriétaire d'abord (réinitialisation par e-mail + 2FA), puis verrouillage des 5 comptes de démonstration (`lock-demo-accounts.php`, à blanc puis `--apply`) | préflight DEV : 0 compte exposé |
| R9 | Purge des copies locales (S8) ; historique Git : `git filter-repo` coordonné **optionnel** (les secrets étant tournés, la purge réduit le bruit mais impose un force-push) | 0 occurrence locale |

**Surveillance** (à chaque étape) : `who`, `last -a`, `ps -eo user,args | grep sshd-session` ; journal SSH (`auth.log` / `journalctl -u ssh`) : connexions `Accepted password` pour les comptes concernés depuis le 2026-04-19, adresses inconnues ; journal du panneau ISPConfig ; journal d'audit Leezr (`auth.login`) des comptes S10.

## 4. Impacts potentiels

| Cible | Impact | Mitigation |
|---|---|---|
| DEV | coupure SSH si la clé n'est pas confirmée avant R2 / R5 | R0, une étape à la fois, session root ouverte |
| PROD | perte du déploiement CI si l'ancienne clé est retirée trop tôt (R6) | retrait après run réussi ; aucun déploiement PROD pendant la séquence |
| ISPConfig | blocage du panneau (certificats, cron, PHP) | console hébergeur ; rotation pendant une fenêtre calme |
| Applications | aucune : l'application n'utilise pas le mot de passe SSH ; comptes de service API indépendants | — |

## 5. Dépendances CI/CD

- Workflow « Build & Deploy » : **push vers `dev` ou `main` = déploiement immédiat** ; secrets `VPS_HOST`, `VPS_PORT`, `VPS_USER`, `VPS_SSH_KEY` (communs aux deux branches) ; il copie puis exécute le `deploy/deploy_release.sh` **du commit poussé**.
- Aucun webhook (vérifié) ; aucune clé de déploiement de dépôt.
- Le préflight du déploiement (ADR-900) s'exécute désormais **avant toute modification partagée** (§6).

## 6. Corrections locales faites pendant cette préparation (dépôt seulement)

- `deploy/deploy_release.sh` : le préflight s'exécute **juste après** le dépaquetage dans la nouvelle release (étapes 1 à 3, qui n'écrivent que dans ce dossier) et **avant** les dépendances système `sudo` (ex-[0/9]), l'écriture du `.env` partagé ([4/9]), la sauvegarde et les migrations ; en cas de refus, la release inachevée est **supprimée** (piège `rollback.sh`) et le script s'arrête (code 1) ; lecture de `DB_DATABASE` durcie. Section testée isolément (refus → code 1, release supprimée, aucune suite ; accord → poursuite).
- **`scripts/ops/dev-preflight-readonly.php`** : préflight **sans push** exécutable avec la release **déjà installée** : configuration **effective** (cache de configuration compris), base et version serveur, migrations RC déjà appliquées, comptes au mot de passe public (e-mails), sauvegardes, workers, planificateur, ClamAV. Lecture seule. Testé sur la copie locale des données DEV : refus attendu (6 comptes), 0 / 11 migrations RC.

## 7. Sauvegardes

| Cible | État | À faire avant toute rotation / déploiement |
|---|---|---|
| `leezr` local | vérifiée + restauration prouvée (doc 42) | — |
| DEV | sauvegardes serveur et poste du 19/11 ; état actuel non vérifié | dump vérifié (empreinte, « Dump completed », restauration sur clone local) |
| PROD | sauvegarde de déploiement à chaque `main` (PROD seulement jusqu'ici) | dump vérifié hors serveur avant R3 / R6 |
| Configuration serveur | aucune copie connue | copie de `sshd_config.d`, `authorized_keys` des comptes, `.env` partagés (hors dépôt, chiffrée) avant R2 |

## 8. Actions nécessitant votre GO (opérations exactes)

| GO | Opération | Exécutant |
|---|---|---|
| GO-A | Lancer `scripts/ops/dev-preflight-readonly.php` sur DEV via la clé agent DEV (`ssh leezr-dev 'php /tmp/dev-preflight-readonly.php <release courante> --expect-database=<base DEV>'` après copie du script), **lecture seule** | agent |
| GO-B | R0 → R5 (rotation SSH DEV / PROD / ISPConfig, durcissement `sshd`) | **vous / administrateur root** (aucun secret dans une session de l'agent) |
| GO-C | R6 (clés CI distinctes, environnements GitHub) : préparation du workflow en local par l'agent, ajout des secrets et clés par vous | partagé |
| GO-D | R7 (clé Stripe de test) | vous (tableau de bord Stripe) |
| GO-E | R8 (comptes applicatifs DEV, ADR-900 §7) : sauvegarde DEV, puis `lock-demo-accounts.php` à blanc puis `--apply` ; votre réinitialisation d'`admin@leezr.com` d'abord | agent (verrouillage) + vous (propriétaire) |
| GO-F | R9 (purge des copies locales ; purge d'historique optionnelle avec force-push) | agent (local) ; force-push = GO séparé |
| GO-G | PROD / ISPConfig : toute intervention, chacune séparément | vous |

## 9. Critères de réussite

Ancien mot de passe SSH refusé sur DEV, PROD et ISPConfig ; authentification SSH par mot de passe refusée ; clés inconnues retirées ; clés CI distinctes par environnement et runs CI réussis ; aucune connexion suspecte dans les journaux depuis le 2026-04-19 (ou incident ouvert) ; préflight DEV en lecture seule **OK** (0 compte exposé, `APP_ENV` ≠ local / testing, `APP_DEBUG` off, bonne base) ; copies locales purgées.

## 10. Conditions pour lever le NO-GO DEV

1. GO-A exécuté : configuration effective de DEV connue.
2. GO-B au moins R0 → R2 et R5 sur DEV : mot de passe DEV tourné, authentification par mot de passe coupée.
3. GO-E : comptes applicatifs DEV neutralisés, préflight **OK**.
4. Sauvegarde DEV vérifiée et restaurée sur clone.
5. Puis seulement : GO déploiement (push `dev`), qui exécutera le préflight serveur avant toute modification.

PROD et ISPConfig : traitement séparé (GO-B R3 / R4, GO-G), indépendant de la levée du NO-GO DEV mais **prioritaire** pour la sécurité générale.
