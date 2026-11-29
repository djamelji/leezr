# Leezr — Runbook de sécurisation avant déploiement (ADR-934.3, ADR-900/901)

Ordre d'exécution = ordre de criticité. **Une étape n'est commencée que lorsque la précédente est vérifiée.**
Aucun secret n'est écrit dans un ticket, un commit, un chat ou une session d'agent : générez-les et collez-les
uniquement dans le gestionnaire de mots de passe, GitHub, Stripe ou le serveur.

Rôles : **[VOUS]** propriétaire (GitHub, Stripe, poste) · **[ROOT]** administrateur root du VPS · **[CODE]** déjà fait localement (commit, non poussé).

Variables utilisées ci-dessous (remplacez-les) : `VPS=213.32.20.37`, `REPO=<propriétaire>/<dépôt>`.
Comptes : `jliouidevleezr` / `jliouiprodleezr` = comptes shell **ISPConfig** (humains) ; la CI utilisera deux comptes **système
dédiés** créés à l'étape 3 : `leezr-deploy-dev` (web3 seulement) et `leezr-deploy-prod` (web2 seulement).

---

## Étape 0 — Canal de secours [ROOT] (5 min)
1. Vérifier l'accès à la **console de secours de l'hébergeur** (KVM / mode rescue) **avant** toute modification SSH.
2. Garder **une session root ouverte** pendant les étapes 1 à 3 ; tester chaque changement depuis une **seconde** session.

Vérification : la console de secours affiche l'invite de connexion du VPS.

## Étape 1 — S1 : mot de passe SSH / ISPConfig / boîte mail (le plus critique : public) [ROOT] + [VOUS]
Le même mot de passe ouvre les deux comptes de déploiement, l'administrateur ISPConfig et la boîte mail Platform.

1. [VOUS] ISPConfig › *Sites › Utilisateur shell* `jliouidevleezr` puis `jliouiprodleezr` : nouveau mot de passe aléatoire
   (jamais réutilisé, non noté ailleurs que le gestionnaire). Le faire dans ISPConfig : il réécrit les comptes système à chaque modification.
2. [VOUS] ISPConfig (panneau) : *Outils › Mot de passe et langue* → nouveau mot de passe administrateur (généré, ≥ 24 caractères).
3. [VOUS] ISPConfig : *E-mail › Boîte* de l'adresse Platform → nouveau mot de passe. Puis [ROOT] (ou compte de l'environnement)
   mettre à jour `MAIL_PASSWORD` / mot de passe IMAP dans `shared/.env` de **web3 et web2** (éditeur, jamais `echo`), puis :
   ```
   cd /var/www/clients/client1/web3/current && php8.4 artisan config:cache   # puis idem web2
   ```

**Vérifier** :
```
ssh -o PubkeyAuthentication=no -o PreferredAuthentications=password jliouidevleezr@213.32.20.37   # → Permission denied
ssh -o PubkeyAuthentication=no -o PreferredAuthentications=password jliouiprodleezr@213.32.20.37  # → Permission denied
```
L'ancien mot de passe ISPConfig et l'ancien mot de passe IMAP sont refusés (connexion au panneau / au webmail).

## Étape 2 — S4 / S5 : SSH sans mot de passe, clés inconnues retirées [ROOT]
1. Fichier prioritaire (le premier lu l'emporte) `/etc/ssh/sshd_config.d/00-leezr-hardening.conf` :
   ```
   PasswordAuthentication no
   KbdInteractiveAuthentication no
   PermitRootLogin prohibit-password
   ```
2. `sshd -t && systemctl reload ssh` (garder la session root ouverte).
3. Inventaire des clés : pour `root`, `jliouidevleezr`, `jliouiprodleezr` :
   ```
   ssh-keygen -lf ~<compte>/.ssh/authorized_keys
   ```
   Supprimer toute clé non identifiée (S5 : 2 clés inconnues sur le compte DEV) et **l'ancienne clé CI** (empreinte de `VPS_SSH_KEY`).
4. Retirer le `sudo` sans mot de passe du compte CI : `grep -rn NOPASSWD /etc/sudoers /etc/sudoers.d/` → supprimer la ligne
   correspondante (`visudo -f <fichier>`).

**Vérifier** : `sshd -T | grep -Ei 'passwordauthentication|kbdinteractive|permitrootlogin'` → `no / no / prohibit-password` ;
une connexion par mot de passe est refusée ; l'ancienne clé CI est refusée.

## Étape 3 — S2 : une clé CI par environnement, privilèges minimaux [VOUS] + [ROOT]
1. [VOUS] Sur votre poste (hors dépôt) :
   ```
   ssh-keygen -t ed25519 -N '' -C leezr-ci-staging    -f ~/leezr_ci_staging
   ssh-keygen -t ed25519 -N '' -C leezr-ci-production -f ~/leezr_ci_production
   ```
2. [ROOT] Comptes système dédiés (sans mot de passe, membres de `client1`), propriétaires des releases de LEUR site :
   ```
   useradd -m -s /bin/bash -G client1 leezr-deploy-dev  && passwd -l leezr-deploy-dev
   useradd -m -s /bin/bash -G client1 leezr-deploy-prod && passwd -l leezr-deploy-prod
   stat -c '%U:%G %n' /var/www/clients/client1/web3/{releases,shared,shared/storage} /var/www/clients/client1/web2/{releases,shared,shared/storage}
   chown -R leezr-deploy-dev:client1  /var/www/clients/client1/web3/releases && chmod -R g+rwX /var/www/clients/client1/web3/shared/storage
   chown -R leezr-deploy-prod:client1 /var/www/clients/client1/web2/releases && chmod -R g+rwX /var/www/clients/client1/web2/shared/storage
   install -d -m 700 -o leezr-deploy-dev  /var/www/clients/client1/web3/shared/backups && chown -R leezr-deploy-dev  /var/www/clients/client1/web3/shared/backups
   install -d -m 700 -o leezr-deploy-prod /var/www/clients/client1/web2/shared/backups && chown -R leezr-deploy-prod /var/www/clients/client1/web2/shared/backups
   chown leezr-deploy-dev:client1 /var/www/clients/client1/web3/shared/.env  && chmod 640 /var/www/clients/client1/web3/shared/.env
   chown leezr-deploy-prod:client1 /var/www/clients/client1/web2/shared/.env && chmod 640 /var/www/clients/client1/web2/shared/.env
   install -d -m 700 -o leezr-deploy-dev  ~leezr-deploy-dev/.ssh
   install -d -m 700 -o leezr-deploy-prod ~leezr-deploy-prod/.ssh
   echo 'restrict <contenu de leezr_ci_staging.pub>'    >> ~leezr-deploy-dev/.ssh/authorized_keys
   echo 'restrict <contenu de leezr_ci_production.pub>' >> ~leezr-deploy-prod/.ssh/authorized_keys
   chown leezr-deploy-dev  ~leezr-deploy-dev/.ssh/authorized_keys;  chmod 600 ~leezr-deploy-dev/.ssh/authorized_keys
   chown leezr-deploy-prod ~leezr-deploy-prod/.ssh/authorized_keys; chmod 600 ~leezr-deploy-prod/.ssh/authorized_keys
   ```
   Vérifier : `ls -l` montre chaque site détenu par SON compte ; `sudo -u leezr-deploy-dev touch /var/www/clients/client1/web2/releases/x` → **refusé**.
3. [ROOT] Provisionnement unique (paquets, workers systemd par environnement, assistant privilégié, sudoers limité) —
   copier `deploy/root/` du dépôt local sur le serveur puis :
   ```
   bash deploy/root/provision.sh leezr-deploy-dev leezr-deploy-prod
   ```
   Désormais un compte de déploiement ne peut exécuter en root **que** `/usr/local/sbin/leezr-deploy-helper <son environnement> …`
   (déverrouiller/verrouiller la racine web, propriétaire de `bootstrap/cache` d'une release, recharger PHP-FPM, redémarrer ses workers).
4. [ROOT] Empreinte de la clé hôte (à épingler) : `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`.
   [VOUS] `ssh-keyscan -t ed25519 213.32.20.37 > ~/leezr_known_hosts` puis `ssh-keygen -lf ~/leezr_known_hosts` : **les deux empreintes doivent être identiques**.
5. [VOUS] Secrets **d'environnement** GitHub (jamais au niveau dépôt) :
   ```
   gh secret set DEPLOY_SSH_KEY     --env staging    < ~/leezr_ci_staging
   gh secret set DEPLOY_USER        --env staging    --body leezr-deploy-dev
   gh secret set DEPLOY_HOST        --env staging    --body 213.32.20.37
   gh secret set DEPLOY_PORT        --env staging    --body 22
   gh secret set DEPLOY_KNOWN_HOSTS --env staging    < ~/leezr_known_hosts
   gh secret set DEPLOY_SSH_KEY     --env production < ~/leezr_ci_production
   gh secret set DEPLOY_USER        --env production --body leezr-deploy-prod
   gh secret set DEPLOY_HOST        --env production --body 213.32.20.37
   gh secret set DEPLOY_PORT        --env production --body 22
   gh secret set DEPLOY_KNOWN_HOSTS --env production < ~/leezr_known_hosts
   gh secret delete VPS_SSH_KEY; gh secret delete VPS_USER; gh secret delete VPS_HOST; gh secret delete VPS_PORT
   rm -P ~/leezr_ci_staging ~/leezr_ci_production          # macOS : effacement de la clé privée locale
   ```
6. [ROOT] Vérifier le moindre privilège : `sudo -l -U leezr-deploy-dev` → seule ligne `leezr-deploy-helper staging *` ;
   `sudo -u leezr-deploy-dev sudo -n /usr/local/sbin/leezr-deploy-helper production lock` → **refusé**.

**Vérifier** : `gh secret list` (dépôt) ne contient plus `VPS_*` ; `gh secret list --env staging` et `--env production` listent les 5 secrets.

## Étape 4 — Protection GitHub [VOUS]
1. Environnement `production` : relecteur obligatoire (vous), branche autorisée `main` seulement :
   ```
   UID=$(gh api user --jq .id)
   gh api -X PUT repos/$REPO/environments/production --input - <<EOF
   {"reviewers":[{"type":"User","id":$UID}],"deployment_branch_policy":{"protected_branches":false,"custom_branch_policies":true}}
   EOF
   gh api -X POST repos/$REPO/environments/production/deployment-branch-policies -f name=main
   gh api -X PUT repos/$REPO/environments/staging --input - <<EOF
   {"deployment_branch_policy":{"protected_branches":false,"custom_branch_policies":true}}
   EOF
   gh api -X POST repos/$REPO/environments/staging/deployment-branch-policies -f name=dev
   ```
2. Branches `main` et `dev` : ni force push ni suppression :
   ```
   for B in main dev; do gh api -X PUT repos/$REPO/branches/$B/protection --input - <<EOF
   {"required_status_checks":null,"enforce_admins":false,"required_pull_request_reviews":null,"restrictions":null,"allow_force_pushes":false,"allow_deletions":false}
   EOF
   done
   ```

**Vérifier** : `gh api repos/$REPO/branches/main/protection --jq '.allow_force_pushes.enabled'` → `false` ;
`gh api repos/$REPO/environments/production --jq '.protection_rules[].type'` → `required_reviewers` et `branch_policy`.

## Étape 5 — S6 : Stripe (mode test) [VOUS]
Tableau de bord Stripe, **mode test** : *Développeurs › Clés API › Clé secrète › Régénérer* ; *Webhooks › point de terminaison › Régénérer le secret de signature*.
Reporter les nouvelles valeurs dans `shared/.env` de DEV uniquement (éditeur), puis `php8.4 artisan config:cache`.
**Vérifier** (sur votre poste, sans coller la clé ici) : `curl -s -o /dev/null -w '%{http_code}' https://api.stripe.com/v1/balance -u <ANCIENNE_CLÉ>:` → `401`.

## Étape 6 — Webhook hérité [ROOT]
```
ls -l /var/www/clients/client1/web*/web/webhook.php /var/www/*/web/webhook.php 2>/dev/null
rm -f <chaque fichier trouvé>
```
**Vérifier** : `curl -s -o /dev/null -w '%{http_code}' https://leezr.com/webhook.php` et `https://dev.leezr.com/webhook.php` → `404` ;
`gh api repos/$REPO/hooks --jq length` → `0` (déjà le cas). Le script `deploy.sh` du dépôt est un bouchon inactif (ADR-833).

## Étape 7 — S8 : copies locales [VOUS]
- Retirer de `.claude/settings.local.json` toutes les entrées contenant `sshpass` (96) — fichier ignoré par git.
- Les fichiers de mémoire de l'agent contenant l'ancien mot de passe ont été expurgés (ADR-934.3).

## Étape 8 — S7 : comptes applicatifs au mot de passe public [moi, sur votre GO, après les étapes 1-4]
Avec un accès conforme (clé d'environnement), sur DEV puis PROD, en tant que compte de l'environnement :
```
cd <app>/current && php8.4 docs/bmad/leezr-4-0/incident-833/lock-demo-accounts.php --dry-run   # puis sans --dry-run
php8.4 artisan deploy:preflight --target=dev  --expect-database=<base DEV>                    # doit rapporter 0 compte exposé
```

---

## Procédures avant chaque déploiement

**Sauvegarde vérifiée** (en plus de celle que `deploy_release.sh` fait avant migration), par environnement :
```
cd /var/www/clients/client1/<webN>
umask 077; F=shared/backups/pre-deploy-$(date +%Y%m%d-%H%M).sql.gz
php8.4 -r '$e=parse_ini_file("shared/.env",false,INI_SCANNER_RAW);file_put_contents("/tmp/leezr.cnf","[client]\nuser={$e["DB_USERNAME"]}\npassword={$e["DB_PASSWORD"]}\nhost={$e["DB_HOST"]}\n");'
mysqldump --defaults-extra-file=/tmp/leezr.cnf --single-transaction --quick --routines --no-tablespaces <base> | gzip > $F
rm -f /tmp/leezr.cnf; gzip -t $F && zcat $F | tail -1      # → « Dump completed »
tar czf shared/backups/pre-deploy-files-$(date +%Y%m%d-%H%M).tgz shared/.env shared/storage/app
```

**Préflight (lecture seule)** : `cd current && php8.4 artisan deploy:preflight --target=<dev|prod> --expect-database=<base>`
et `php8.4 scripts/ops/dev-preflight-readonly.php` ; tout refus = pas de déploiement. Le workflow le rejoue de toute façon
avant toute écriture partagée.

**Rollback**
- Code : `bash /var/www/clients/client1/<webN>/current/deploy/rollback.sh /var/www/clients/client1/<webN> --list` puis
  `… rollback.sh /var/www/clients/client1/<webN> <release>` (passe par l'assistant privilégié de l'environnement).
- Base (seulement si les migrations de la release défaite sont incompatibles) : restaurer la sauvegarde pré-déploiement
  `gunzip -c <sauvegarde> | mysql --defaults-extra-file=/tmp/leezr.cnf <base>` (même fichier d'options, supprimé après).

## Déroulé du déploiement (après les étapes 1 à 6 vérifiées)
1. `git push origin dev` → déploiement **staging** automatique (garde : push sur `dev` uniquement).
2. Recette DEV (Platform et Company).
3. Fusion `dev` → `main` (push de `main` : **aucun** déploiement automatique).
4. GitHub › Actions › *Build & Deploy* › *Run workflow* sur `main`, cible `production`, confirmation `DEPLOY-PRODUCTION`
   → approbation du relecteur de l'environnement `production` → déploiement.
5. Recette PROD.
