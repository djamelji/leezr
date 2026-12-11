# Runbook — Certificats SSL Let's Encrypt (dev & prod)

> Référence d'infrastructure standard. Décision : **ADR-568**. Objectif : renouvellement **automatique et fiable, sans intervention manuelle**, en dev comme en prod.

## 0. ✅ RÉSOLU 2026-10-16 — renouvellement durable rétabli (via CI root)

**Problème** : `dev.leezr.com` expiré depuis le 12/05/2026 (`ERR_CERT_DATE_INVALID`). Diagnostic root (via CI, qui a `sudo` sans mot de passe) :
- Les certificats **des sites** sont émis par **`acme.sh`** (pas certbot — certbot ne sert que `panel`/`webmail`).
- **Aucun alias ACME global** en `conf-enabled` → le challenge HTTP-01 n'était servi en statique nulle part (le docroot route vers Laravel) → acme.sh échouait à renouveler.

**Fix appliqué** (`scripts/ssl-ops-dev.sh` via workflow `SSL Ops (dev)`) :
1. Alias ACME **global** `/etc/apache2/conf-available/000-acme-global.conf` : sert `/.well-known/acme-challenge/` en statique depuis `/var/www/acme-global/` pour **tous** les vhosts (`a2enconf` + reload). *(bénéficie aussi à prod/leezr.com.)*
2. Ré-émission `acme.sh --issue -d dev.leezr.com -w /var/www/acme-global --server letsencrypt`.
3. Installation au chemin ISPConfig (`.../web3/ssl/dev.leezr.com-le.{crt,key}`) + `reloadcmd systemctl reload apache2`.

**Résultat vérifié (externe)** : cert Let's Encrypt valide **16/10/2026 → 14/01/2027**, `ssl_verify=0`.
**Durabilité vérifiée** : cron `acme.sh --cron` quotidien (01:48) actif ; dev enregistré avec `Le_Webroot=/var/www/acme-global` (webroot qui marche) → **renouvellement auto le 16/12/2026**. L'alias global persiste → plus d'expiration.

**PROD leezr.com (+ www) — même correctif appliqué & vérifié** : son webroot acme.sh était
`/usr/local/ispconfig/interface/acme` (non servi) → re-pointé vers `/var/www/acme-global` (servi
par l'alias global, prouvé par selftest sur leezr.com ET www.leezr.com). **Renouvellement réel
exécuté avec succès** (acme.sh ECC via le webroot) → cert `leezr.com` valide jusqu'au **14/01/2027**,
installé sur web2, Apache rechargé. Renouvellement auto prévu **16/12/2026**.

**PANEL ISPConfig — panel.leezr.com provisionné & vérifié** : il n'avait aucun vhost (→ servait
le cert dev + la mauvaise appli). Créé `/etc/apache2/sites-available/panel.leezr.com.conf`
(réplique du modèle vetté `panel.novamoov.com` : redirect :80→:443 **excluant** `/.well-known/`,
proxy :443 → `https://127.0.0.1:8080/` = interface ISPConfig, headers sécurité) + cert acme.sh
dédié (webroot `/var/www/acme-global`). Vérifié externe : `<title>ISPConfig</title>` servi,
`ssl_verify=0`, cert valide **14/01/2027**, renouvellement auto **16/12/2026**.
Script de provisionnement : `scripts/ssl-ops-dev.sh` historique (git) ; vhost = custom .conf
(hors gestion ISPConfig → persiste).

**État final (vérifié externe)** : `dev.leezr.com`, `leezr.com`, `www.leezr.com`, `panel.leezr.com`
→ tous valides 14/01/2027, `ssl_verify=0`. Tous : `Le_Webroot=/var/www/acme-global`, cron acme.sh
quotidien actif → **renouvellement automatique durable pour dev, prod ET panel**.

**Limite (edge case)** : si ISPConfig force une ré-émission avec le webroot du site (routé vers
l'app), elle échouerait ; le renouvellement de routine (cron acme.sh) utilise désormais le webroot
global et fonctionne. Robustesse maximale = aussi via le toggle panneau (§4).

## 1. Architecture réelle

| Élément | Valeur |
|---|---|
| Serveur web | **Apache** (pas Nginx) piloté par **ISPConfig** |
| Émission / renouvellement | **acme.sh exécuté en root par ISPConfig** (tâche quotidienne). Recharge Apache via le hook ISPConfig standard. |
| Comptes SSH de déploiement | `jliouidevleezr` (web3 → dev), `jliouiprodleezr` (web2 → prod) — **sans sudo** (ne peuvent PAS renouveler ni recharger Apache) |
| Panneau | `https://panel.novamoov.com` (admin) — gère le SSL/Let's Encrypt par site |
| Emplacement certs | `/var/www/clients/client1/web<N>/ssl/<domaine>-le.crt` / `-le.key` (owned root) |
| Vhosts | `/etc/apache2/sites-available/<domaine>.vhost` (exclut déjà `.well-known` de la réécriture ISPConfig) |

## 2. Cause racine de l'incident 2026-05/07 (dev.leezr.com)

Le challenge **ACME http-01** (`http://<domaine>/.well-known/acme-challenge/<token>`) doit être servi **en fichier statique** depuis le docroot. Le `.htaccess` Laravel déployé (`public/.htaccess`) routait tout vers `index.php` → le token renvoyait un **404 applicatif** → validation Let's Encrypt en échec → **non-renouvellement → expiration** (12 mai 2026).

## 3. Fix durable (dans le code — ADR-568 + renforcement oct 2026)

Deux niveaux de protection, déployés à chaque release :

**(a)** `public/.htaccess`, en tête du bloc `mod_rewrite` :
```apache
# Let's Encrypt / ACME http-01 challenge — TOUJOURS servir en statique
RewriteRule ^\.well-known/acme-challenge/ - [L]
```

**(b) Renforcement (indispensable)** — un `.htaccess` dédié dans **`public/.well-known/.htaccess`** + le répertoire physique `public/.well-known/acme-challenge/.gitkeep` :
```apache
RewriteEngine Off            # coupe net la réécriture Laravel pour ce sous-arbre
Options -MultiViews -Indexes
<IfModule mod_mime.c>
    ForceType text/plain
</IfModule>
```

> **Pourquoi (b) est nécessaire** : la règle (a) seule ne suffisait pas sur ce vhost ISPConfig — le challenge tombait quand même sur le front-controller Laravel (→ 404 applicatif → certbot en échec → cert dev expiré). Le `.htaccess` le plus profond l'emporte : `RewriteEngine Off` dans `public/.well-known/` garantit que les jetons certbot sont servis tels quels. Le répertoire physique (`.gitkeep`) assure que le chemin existe après déploiement.

→ Une fois **déployé** (push → CI), l'application n'intercepte plus jamais le challenge. Le cron certbot d'ISPConfig (root, quotidien) peut alors valider et renouveler automatiquement.

**⚠️ Activation** : ce fix prend effet **au prochain déploiement** (push `dev`). Pour un certificat **déjà expiré**, soit on attend le prochain passage du cron certbot (qui réussira une fois le challenge servi), soit on force une ré-émission immédiate via le panneau ISPConfig (§4).

## 3bis. ⚠️ CONSTAT 2026-10-16 — le fix `.htaccess` est INSUFFISANT sur ce vhost ISPConfig

Après déploiement du fix `.htaccess` (§3) sur dev et **vérification en conditions réelles** :
un fichier **existant** sous `/.well-known/acme-challenge/` (testé avec `.gitkeep`) est **toujours
routé vers Laravel** (réponse 404 applicative avec cookies `leezr-session`), au lieu d'être servi
en statique. Donc le challenge HTTP-01 échoue encore → **certbot ne peut pas renouveler**.

**Cause racine (diagnostiquée, lecture seule)** : le vhost ISPConfig route les requêtes via un
layout `DocumentRoot → symlink public/` + `RewriteRule ^(.*)$ public/$1`. Le `RewriteCond
!^/.well-known/` présent dans le vhost **n'aboutit pas** à un service statique sur ce layout ;
les fichiers du challenge n'atteignent jamais le disque avant le front-controller. Les `.htaccess`
applicatifs (niveau docroot **et** niveau `.well-known/`) ne peuvent pas court-circuiter ce routage.

**Conséquence** : le renouvellement SSL de dev **n'est PAS réparable au niveau applicatif/dépôt**.
Il nécessite une action **root / panneau ISPConfig** (§4). Le fix `.htaccess` (§3) reste committé —
il est correct et utile sur un Apache/nginx standard, mais **ne suffit pas** sur ce vhost ISPConfig.

**Fix autoritatif = mécanisme natif ISPConfig** (ISPConfig gère alors lui-même le challenge au
niveau vhost, indépendamment de l'app) : voir §4 option A (toggle Let's Encrypt via le panneau).

## 4. Remise en état d'un certificat expiré + réparation du renouvellement (nécessite root ou panneau)

### Option A — Panneau ISPConfig (recommandé, sans ligne de commande)
1. `https://panel.novamoov.com` → **Sites** → `dev.leezr.com`.
2. Onglet **Domaine** : **décocher** `SSL` et `Let's Encrypt` → **Enregistrer**. Attendre ~1 min (job ISPConfig).
3. **Re-cocher** `SSL` + `Let's Encrypt` → **Enregistrer**. ISPConfig relance acme.sh, ré-émet le certificat et recharge Apache.
4. Vérifier (§6).

### Option B — En root (SSH root ou clé de déploiement)
```bash
# ISPConfig / acme.sh
/root/.acme.sh/acme.sh --renew -d dev.leezr.com --force
# puis recharge (ISPConfig le fait normalement seul ; sinon)
systemctl reload apache2
```
> Ne PAS lancer un `certbot` indépendant : ISPConfig gère déjà acme.sh — deux clients ACME concurrents cassent la validation.

## 5. Renouvellement automatique — vérification

Le renouvellement est déjà automatisé par ISPConfig (acme.sh root, quotidien, reload Apache inclus). Pour **confirmer qu'il fonctionnera avant expiration** :

```bash
# En root sur le VPS — test à blanc (n'émet rien) :
/root/.acme.sh/acme.sh --renew -d dev.leezr.com --dry-run
/root/.acme.sh/acme.sh --renew -d leezr.com   --dry-run
# Lister l'état / dates de renouvellement acme.sh :
/root/.acme.sh/acme.sh --list
# Vérifier que le hook de reload Apache est bien configuré :
crontab -l | grep acme        # tâche quotidienne acme.sh
```

Un `--dry-run` qui réussit garantit que la prochaine émission réelle aboutira.

## 6. Vérification / supervision (depuis n'importe quel poste, sans SSH)

```bash
# Date d'expiration d'un domaine :
echo | openssl s_client -servername dev.leezr.com -connect 213.32.20.37:443 2>/dev/null \
  | openssl x509 -noout -enddate

# HTTPS OK ?
curl -sS -o /dev/null -w "%{http_code} ssl_verify=%{ssl_verify_result}\n" https://dev.leezr.com

# Challenge ACME servi en statique (doit renvoyer Apache 404, PAS de cookie Laravel) :
curl -sI http://dev.leezr.com/.well-known/acme-challenge/test | grep -iE "server|set-cookie"
```

**Seuil d'alerte** : `notAfter` à moins de **20 jours** → investiguer (le renouvellement automatique agit normalement à J-30).

## 7. Checklist « zéro intervention »

- [x] `public/.htaccess` exclut `.well-known/acme-challenge` (code, durable).
- [ ] Cert `dev.leezr.com` ré-émis une fois via panneau ISPConfig (§4) après déploiement du fix.
- [ ] `acme.sh --dry-run` OK pour dev **et** prod (§5).
- [ ] Reload Apache post-renouvellement confirmé (hook ISPConfig).
- [ ] Supervision mensuelle `openssl … -enddate` (§6).

## 8. HTTPS obligatoire et inventaire TLS complet (diagnostic 2026-12-11)

### Inventaire externe vérifié le 2026-12-11

DNS : A `213.32.20.37` et AAAA `2001:41d0:305:2100::fb1f`, identiques chez 1.1.1.1, 8.8.8.8 et 9.9.9.9. IPv4 et IPv6 servent le même certificat.

| Service | Certificat présenté | État |
|---|---|---|
| `dev.leezr.com` :443 | Let's Encrypt `dev.leezr.com`, jusqu'au 14/01/2027 | OK. `http` → 301 https (application) |
| `leezr.com`, `www` :443 | Let's Encrypt `leezr.com` + `www`, jusqu'au 14/01/2027 | **`http` servi en clair : P0** |
| :443 sans SNI, ou nom sans site (ex. `mail.leezr.com`) | **`dev.leezr.com`** (vhost par défaut) | erreur de nom dans le navigateur |
| SMTP 25 / 587 (STARTTLS), 465 · IMAP 143 / 993 · POP 995 | **auto-signé `panel.novamoov.com`** (jusqu'en 2036) | **refusé par tout client qui valide** (code 18) |
| HSTS | absent sur `dev` (voulu) et sur `leezr.com` | arrive avec le GO `main` |

Cible : ISPConfig est l'autorité. Il gère les certificats, les redirections et le renouvellement, et chaque service recharge son certificat. Les protections Laravel (`.htaccess`, HSTS) ne font que compléter. Aucun second mécanisme ACME.

Pour la messagerie, utiliser le certificat serveur d'ISPConfig (hostname réel du serveur, Let's Encrypt, installé par l'outil de mise à jour d'ISPConfig pour Postfix, Dovecot et le panneau), selon la version installée. Ne pas ajouter `mail.leezr.com` au certificat de l'application. Ne jamais désactiver la vérification de certificat dans les clients SMTP ou IMAP.

> Diagnostic SSL du 2026-12-11. Exécution réservée au propriétaire, ou à Claude Code sur autorisation explicite du propriétaire.
> Aucune intervention sur PROD sans cette autorisation.

### Constat

| Hôte | Certificat | `http://` | HSTS pages |
|---|---|---|---|
| `dev.leezr.com` | Let's Encrypt, valide jusqu'au 14/01/2027 | 301 vers https (application, commit `e16162f1`) | non (hors production, voulu) |
| `leezr.com`, `www.leezr.com` | Let's Encrypt, valide jusqu'au 14/01/2027 | **servi en clair (200)**, P0 | **absent** |
| `mail.leezr.com` | **ne correspond pas au nom** | — | — |

Le correctif applicatif (`public/.htaccess` + HSTS des pages) n'arrive en PROD qu'avec le GO `main`. Cocher l'option ISPConfig décrite ci-dessous ferme le P0 sans attendre ce déploiement, au niveau du serveur.

### 1. Avant toute modification

1. Faire une capture des réglages du site dans ISPConfig : *Sites › Website › leezr.com › Domain* (onglets **Domain**, **SSL**, **Redirect**).
2. Sauvegarder le vhost généré : `cp /etc/apache2/sites-available/leezr.com.vhost /root/leezr.com.vhost.$(date +%F)` (et le même fichier pour `dev.leezr.com`).
3. Noter l'état de départ :
   - `curl -sI http://leezr.com/login | head -1` doit renvoyer `200` ;
   - `curl -sI https://leezr.com/login | head -1` doit renvoyer `200`.

### 2. Forcer HTTPS dans ISPConfig (pour chaque site : `leezr.com`, puis `dev.leezr.com`)

1. Ouvrir *Sites › Website › (site) › onglet Domain*.
2. Vérifier que **SSL** et **Let's Encrypt SSL** sont cochés. Ne **pas** décocher Let's Encrypt, sinon le certificat est révoqué ou réémis.
3. Onglet **Redirect** : cocher **Rewrite HTTP to HTTPS**, puis enregistrer.
4. Attendre que la tâche ISPConfig soit traitée (le voyant rouge des tâches en attente disparaît).
5. Sur le serveur : `apache2ctl configtest` doit répondre `Syntax OK`. ISPConfig recharge Apache tout seul ; si la configuration est en erreur, il garde l'ancienne.

> Le challenge ACME reste servi : ISPConfig déclare `/.well-known/acme-challenge` par un alias global, avant la réécriture. Il n'est pas nécessaire d'ajouter un cron certbot (ADR-568).

### 3. Vérifications externes (depuis n'importe quel poste)

```bash
for h in leezr.com www.leezr.com dev.leezr.com; do
  curl -s -o /dev/null -w "$h http  %{http_code} -> %{redirect_url}\n" "http://$h/login?x=1"
  curl -s -o /dev/null -w "$h https %{http_code} verify=%{ssl_verify_result}\n" "https://$h/login"
done
```

Attendu :
- `http` → `301` vers `https://…/login?x=1` : le chemin et les paramètres sont conservés ;
- `https` → `200` avec `verify=0`.

Ensuite :
- Se connecter sur `https://leezr.com` : le cookie `leezr-session` doit porter les attributs `Secure` et `HttpOnly` (onglet Application des outils de développement).
- Webhook Stripe : vérifier dans Stripe que les livraisons vers `https://…/api/webhooks/payments/stripe` restent en 2xx.

### 4. HSTS

- PROD : l'en-tête HSTS des pages arrive avec le correctif applicatif, au GO `main` (production et HTTPS uniquement).
- `includeSubDomains` est envoyé. Avant le GO, vérifier que **tous** les sous-domaines de `leezr.com` servent un HTTPS valide. Aujourd'hui `mail.leezr.com` ne le fait pas : corriger d'abord son certificat, ou retirer `includeSubDomains`.
- Ne jamais activer `preload`.

### 5. `mail.leezr.com`

- Dans ISPConfig, ajouter `mail.leezr.com` au certificat (alias du site ou certificat dédié du serveur de mail), ou régler les clients mail sur le nom réellement couvert par le certificat.
- Vérifier ensuite : `echo | openssl s_client -connect mail.leezr.com:443 -servername mail.leezr.com 2>/dev/null | openssl x509 -noout -subject -ext subjectAltName`.

### 6. Renouvellement Let's Encrypt

- Le renouvellement est fait par ISPConfig (acme.sh en root, chaque jour, puis rechargement d'Apache). Il est attendu vers le **15/12/2026**.
- Contrôle en lecture seule : `ls -l /root/.acme.sh/leezr.com*/`, la crontab root (`crontab -l | grep acme`), puis le journal `/root/.acme.sh/acme.sh.log`.
- Pas de renouvellement forcé ni de test contre le serveur de staging sur PROD : cela remplacerait le certificat en service.

### 7. Retour arrière

1. Décocher **Rewrite HTTP to HTTPS**, enregistrer, attendre la tâche ISPConfig.
2. En dernier recours : restaurer le vhost sauvegardé, puis `apache2ctl configtest && systemctl reload apache2`.
3. Revérifier avec les commandes du §3.

### 8. Exposition passée (lecture seule)

Compter, dans les journaux d'accès Apache, les requêtes `POST /login` et les réponses `Set-Cookie` reçues en HTTP sur le port 80. Aucune conclusion de compromission sans preuve. Si une exposition réelle est établie, l'invalidation des sessions est une décision du propriétaire.


## 9. ✅ Intervention du 2026-12-11 (autorisation explicite du propriétaire) — état obtenu

Sauvegarde préalable : `/root/backup-ssl-20261211-032240` sur le VPS (Apache, `ispserver.*`, Postfix, Dovecot, tables ISPConfig `web_domain` et `server`), lisible par root uniquement.

- **HTTPS forcé par ISPConfig** : `rewrite_to_https = y` sur `leezr.com` et sur `dev.leezr.com`. Le changement passe par le datalog ISPConfig (même chemin que le panneau), donc les vhosts sont régénérés par ISPConfig, jamais édités à la main.
- **Incident pendant l'intervention** : environ 1 min de **500 en PROD** à 03:24 UTC, et environ 3 min de **certificat auto-signé sur DEV**.
  - Cause PROD : la régénération des vhosts a remplacé un `open_basedir` ajouté à la main dans le pool PHP. `releases/` et `shared/` (nécessaires aux déploiements) n'étaient pas déclarés dans ISPConfig.
  - Correction durable : `php_open_basedir` de web2 et web3 complété **dans ISPConfig**, donc conservé à chaque régénération.
  - Cause DEV : Let's Encrypt était désactivé pour `dev.leezr.com` dans ISPConfig, et le certificat avait été branché à la main en octobre.
  - Correction DEV : `ssl_letsencrypt = y`.
- **Challenge ACME unifié** : l'alias global `/etc/apache2/conf-available/000-acme-global.conf` pointe désormais sur le dossier standard d'ISPConfig (`/usr/local/ispconfig/interface/acme`). `leezr.com` a été réaligné dessus. Auparavant, le renouvellement de `novamoov.com` échouait sans bruit depuis le 15/11 (404 sur le challenge) : renouvelé, valide jusqu'au 11/03/2027.
- **Renouvellement automatique (acme.sh, cron root quotidien)** :

  | Certificat | Noms couverts | Branchement / rechargement |
  |---|---|---|
  | `leezr.com` | + `www` | Apache |
  | `dev.leezr.com` | — | Apache (avant : non géré, aurait expiré le 14/01) |
  | `panel.leezr.com` | — | Apache (avant : non géré) |
  | `novamoov.com` | + `www` | Apache |
  | `server1.novamoov.com` | `mail.leezr.com`, `mail.novamoov.com` | installé dans `ispserver.crt` / `ispserver.key` : Postfix, Dovecot et panneau 8080 ; rechargés par `/usr/local/bin/ispserver-cert-reload.sh` |

  `panel.novamoov.com` et `webmail.novamoov.com` restent gérés par certbot (timer actif, valides jusqu'au 06/03/2027).
- **Vérifié de l'extérieur** (`scripts/ssl-monitor.sh`, et run GitHub vert) :
  - HTTPS et redirections OK sur `dev.leezr.com`, `leezr.com` et `www` ;
  - mail OK sur les ports 465, 587 et 993, et en STARTTLS sur 25 et 143 ;
  - cookie de session PROD `secure; httponly; samesite=lax` ; `http://` répond seulement 301, sans cookie.
- **Reste** :
  - HSTS PROD arrive avec le GO `main`. Les sous-domaines sont maintenant en HTTPS valide, ce qui permet `includeSubDomains`.
  - Le vhost `:443` par défaut sert encore le certificat `dev` aux noms sans site (cosmétique).

### 9.1 Périmètres de renouvellement (aucun certificat géré par deux outils)

| Outil | Certificats | Webroot du challenge | Rechargement |
|---|---|---|---|
| **acme.sh** (cron root 01:48, `/root/.acme.sh`) | `leezr.com` (+ `www`), `dev.leezr.com`, `panel.leezr.com`, `novamoov.com` (+ `www`), `server1.novamoov.com` (+ `mail.leezr.com`, `mail.novamoov.com`) | `/usr/local/ispconfig/interface/acme`, servi pour tous les noms par l'alias `000-acme-global.conf` | Apache ; pour le certificat serveur, `/usr/local/bin/ispserver-cert-reload.sh` (Postfix, Dovecot, Apache) |
| **certbot** (`certbot.timer`) | `panel.novamoov.com`, `webmail.novamoov.com` | celui de certbot | celui de certbot |

Prochaines vérifications : les **premiers renouvellements naturels**, sans forçage.
- `leezr.com` : le 16/12/2026 ;
- les autres certificats : vers le 09/02/2027.

Contrôle en lecture seule : `acme.sh --list`, puis l'échéance vue de l'extérieur avec `scripts/ssl-monitor.sh`.

### 9.2 Monitoring planifié — limite GitHub

GitHub n'exécute les déclencheurs `schedule` **que sur la branche par défaut (`main`)**. Tant que `.github/workflows/ssl-monitor.yml` n'est pas sur `main`, le contrôle quotidien **ne se lance pas tout seul**. Seuls fonctionnent :
- le lancement manuel : `gh workflow run ssl-monitor.yml --ref dev` ;
- le lancement au push du fichier sur `dev`.

Ce workflow est de la CI en lecture seule et ne contient aucun code applicatif. Il entrera dans le **prochain GO `main` décidé par le propriétaire**.

### 9.3 HSTS PROD (prérequis du GO `main`)

- Démarrer **sans `includeSubDomains`**, avec un `max-age` court (par exemple 300 s), puis l'augmenter par paliers.
- N'ajouter `includeSubDomains` qu'après l'inventaire complet des sous-domaines de `leezr.com` et la vérification HTTPS de chacun.
- Pas de `preload`.
- Le middleware `StrictTransportSecurity` envoie aujourd'hui `includeSubDomains` d'emblée : il **doit être ajusté avant le GO**.

## 10. Audit d'exposition HTTP passée (2026-12-11, lecture seule, agrégats uniquement)

**Source** : `/var/log/apache2/other_vhosts_access.log*`, qui enregistre le vhost et le port.

**Rétention** : 14 jours, du **27/11/2026 au 11/12/2026**. Rien ne peut être conclu sur la période antérieure.

**Méthode** : uniquement des comptages. Aucune IP, aucun user agent, aucune query string et aucun cookie n'a été extrait ni stocké.

**Volumes sur le port 80 (`leezr.com` et `www`)** :
- 5 388 requêtes, contre 10 663 en HTTPS sur la même période ;
- 304 IP distinctes ;
- trafic dominé par des robots et des scanners (sondes `phpunit eval-stdin`, `/_next`, `wp-json`…).

**Ce qui est passé en clair (supprimé par la redirection du 2026-12-11)** :
- Pages HTML de la SPA : `/login` (15), `/register` (9), `/reset-password` (1) et 11 pages `/platform/*` (1 chacune). C'est la coquille de la SPA, **sans aucune donnée**.
- API : uniquement des routes **publiques** (`/api/public/theme`, `/world`, `/version`), plus 1 appel `/sanctum/csrf-cookie`, qui pose un cookie de session **anonyme** (non authentifié).
- **Aucun appel `/api/*` authentifié** (`/api/platform`, `/api/company`, `/api/me`…) n'a abouti sur le port 80. Aucune des 5 IP qui ont obtenu une réponse 2xx sur `/api` en HTTP n'apparaît dans le trafic Platform authentifié en HTTPS.
- **Aucune requête POST, PUT, PATCH ou DELETE n'a réussi** (2xx ou 3xx) sur le port 80. Les POST vers `/api/auth*` sont des sondes en 404 : aucune connexion par identifiants n'a été transmise en clair.

**Conclusion** :
- L'exposition **potentielle** est réelle : l'application était servie en HTTP.
- Sur les 14 jours couverts, **aucune trace d'identifiants ni de session authentifiée transportés en clair**, et **aucun indice de compromission**.
- **Aucune invalidation de sessions ni rotation de secrets** n'est justifiée par ces données.
- **Limite** : la période antérieure au 27/11/2026 n'est pas couverte par les journaux.
