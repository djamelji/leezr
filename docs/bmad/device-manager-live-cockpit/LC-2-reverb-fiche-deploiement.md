# Fiche de déploiement — Reverb (temps réel Live Cockpit) sur un serveur distant

> **Correction CC1 (2026-12-14) :** DEV et PROD répondent `server: Apache` (Server1 ISPConfig), pas nginx. Les étapes « nginx » de cette fiche (location /app/, proxy_read_timeout, nginx -t) sont remplacées par la procédure Apache : `M-B-reverb-activation-apache.md`. Les prérequis applicatifs restent valables.

> Statut : **activation distante reportée** (décision 2026-12-13, option C, validée par ChatGPT).
> Le DEV distant reste en **polling** (`LIVE_COCKPIT_REALTIME=false`), transport opérationnel. Reverb n'est utilisé
> qu'en environnement local isolé (`LC-2-3-recette.md`). Cette fiche prépare une activation future ; elle ne
> l'autorise pas : toute exécution demande une décision explicite du propriétaire.

## 1. Faits constatés (relevé en lecture seule par Claude Code 1, 2026-12-13)

- DEV (`dev.leezr.com`, compte `web3`) et PROD partagent **le même VPS** (Server1, administré par ISPConfig).
- `web3` n'a **pas de sudo**. L'unité systemd et le proxy WSS nginx exigent `root`.
- Un rechargement nginx est **commun au DEV et à la PROD** : c'est donc une intervention sur la machine de PROD.
- Les ports `127.0.0.1:8080` et `127.0.0.1:8081` sont **déjà pris**. Le port local de Reverb doit être choisi libre
  (`ss -ltn`), puis reporté partout (`REVERB_LOCAL_PORT` ci-dessous).
- nginx doit être modifié **par les directives nginx du site `dev.leezr.com` dans ISPConfig**. Une édition directe du
  vhost serait écrasée à la prochaine régénération.

## 2. Prérequis

1. Décision explicite du propriétaire, avec l'un des deux modes :
   - (A) accès administrateur ponctuel accordé pour cette seule opération ;
   - (B) le propriétaire exécute lui-même les étapes `root` ci-dessous.
2. Une fenêtre calme : le rechargement nginx touche aussi la PROD.
3. Un port loopback libre vérifié : `ss -ltn | grep 127.0.0.1:<port>` doit être vide.
4. LC-2 + LC-3 déjà déployés (migration `platform_live_events`, `cockpit:refresh` actif) : c'est le cas depuis `4309d43f`.
5. Le temps réel Company vérifié par Claude Code 1 : passer `BROADCAST_CONNECTION` à `reverb` concerne aussi les
   diffusions Company (outbox temps réel).

## 3. Procédure (dans cet ordre)

| # | Étape | Qui | Vérification |
|---|---|---|---|
| 1 | Fichier d'environnement DEV : `REVERB_APP_ID` / `REVERB_APP_KEY` / `REVERB_APP_SECRET` générés **sur place** (propres au DEV, jamais relayés ni affichés), `REVERB_HOST=127.0.0.1`, `REVERB_PORT=<port>`, `REVERB_SCHEME=http`, `REVERB_SERVER_HOST=127.0.0.1`, `REVERB_SERVER_PORT=<port>`, `REVERB_ALLOWED_ORIGINS=dev.leezr.com`, `LIVE_COCKPIT_WS_HOST=dev.leezr.com`, `LIVE_COCKPIT_WS_PORT=443`, `LIVE_COCKPIT_WS_SCHEME=https`. **Ne pas encore** toucher `BROADCAST_CONNECTION` ni `LIVE_COCKPIT_REALTIME`. | web3 | les noms de clés sont présents (jamais les valeurs) |
| 2 | Unité systemd d'après `deploy/templates/leezr-reverb.service.example` (`REVERB_LOCAL_PORT=<port>`, `--host=127.0.0.1`, `Restart=always`), `systemctl daemon-reload`, `enable --now`. | root | `ss -ltnp` : écoute sur `127.0.0.1:<port>` uniquement ; `reverb.log` propre |
| 3 | ISPConfig › site `dev.leezr.com` › directives nginx : `location /app/` → `http://127.0.0.1:<port>` avec `proxy_http_version 1.1`, en-têtes `Upgrade` / `Connection "upgrade"`, `Host`, `proxy_read_timeout 120s` ; `/apps/` réservé au loopback (`allow 127.0.0.1; deny all;`). | root | **`nginx -t` avant tout rechargement** ; la PROD répond toujours après |
| 4 | Test de la poignée de main WSS depuis l'extérieur : `wss://dev.leezr.com/app/<clé publique>` → 101 ; une origine étrangère est refusée. | web3 | 101 ; refus hors origine |
| 5 | `BROADCAST_CONNECTION=reverb`, puis **en dernier** `LIVE_COCKPIT_REALTIME=true` ; `php artisan config:cache` ; redémarrage des workers de file. | web3 | `/cockpit/events` annonce le transport `reverb` |
| 6 | Recette temps réel DEV : LIVE sur l'écran, paiement → célébration, arrêt de Reverb → polling annoncé → retour LIVE, iPhone verrouillé/repris, supervision (`Restart=always`), scheduler (`cockpit:refresh`). | CC2 | captures et mesures dans la recette |

## 4. Retour arrière (immédiat, sans root)

1. `LIVE_COCKPIT_REALTIME=false` et `BROADCAST_CONNECTION=<valeur précédente>` dans le fichier d'environnement DEV ;
   `php artisan config:cache` ; redémarrage des workers.
2. Les écrans repassent **d'eux-mêmes** en polling à 15 s, affiché comme tel. Ni rechargement ni réappairage.
3. Ensuite seulement, si besoin (root) : arrêter l'unité, retirer les directives ISPConfig, `nginx -t`, recharger.

## 5. Hors périmètre

- Aucune activation en PROD : elle relève du lot PROD (après LC-6 + RC-1) et d'une décision du propriétaire.
- Avant toute PROD, les codes d'appairage doivent être masqués dans les journaux nginx, du proxy et de la supervision.
