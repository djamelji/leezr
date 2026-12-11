# Runbook — HTTPS obligatoire sur DEV et PROD (ISPConfig)

> Diagnostic SSL du 2026-12-11. Exécution réservée au propriétaire, ou à Claude Code sur autorisation explicite du propriétaire.
> Aucune intervention sur PROD sans cette autorisation.

## Constat

| Hôte | Certificat | `http://` | HSTS pages |
|---|---|---|---|
| `dev.leezr.com` | Let's Encrypt, valide jusqu'au 14/01/2027 | 301 vers https (application, commit `e16162f1`) | non (hors production, voulu) |
| `leezr.com`, `www.leezr.com` | Let's Encrypt, valide jusqu'au 14/01/2027 | **servi en clair (200)**, P0 | **absent** |
| `mail.leezr.com` | **ne correspond pas au nom** | — | — |

Le correctif applicatif (`public/.htaccess` + HSTS des pages) n'arrive en PROD qu'avec le GO `main`. Cocher l'option ISPConfig décrite ci-dessous ferme le P0 sans attendre ce déploiement, au niveau du serveur.

## 1. Avant toute modification

1. Faire une capture des réglages du site dans ISPConfig : *Sites › Website › leezr.com › Domain* (onglets **Domain**, **SSL**, **Redirect**).
2. Sauvegarder le vhost généré : `cp /etc/apache2/sites-available/leezr.com.vhost /root/leezr.com.vhost.$(date +%F)` (et le même fichier pour `dev.leezr.com`).
3. Noter l'état de départ :
   - `curl -sI http://leezr.com/login | head -1` doit renvoyer `200` ;
   - `curl -sI https://leezr.com/login | head -1` doit renvoyer `200`.

## 2. Forcer HTTPS dans ISPConfig (pour chaque site : `leezr.com`, puis `dev.leezr.com`)

1. Ouvrir *Sites › Website › (site) › onglet Domain*.
2. Vérifier que **SSL** et **Let's Encrypt SSL** sont cochés. Ne **pas** décocher Let's Encrypt, sinon le certificat est révoqué ou réémis.
3. Onglet **Redirect** : cocher **Rewrite HTTP to HTTPS**, puis enregistrer.
4. Attendre que la tâche ISPConfig soit traitée (le voyant rouge des tâches en attente disparaît).
5. Sur le serveur : `apache2ctl configtest` doit répondre `Syntax OK`. ISPConfig recharge Apache tout seul ; si la configuration est en erreur, il garde l'ancienne.

> Le challenge ACME reste servi : ISPConfig déclare `/.well-known/acme-challenge` par un alias global, avant la réécriture. Il n'est pas nécessaire d'ajouter un cron certbot (ADR-568).

## 3. Vérifications externes (depuis n'importe quel poste)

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

## 4. HSTS

- PROD : l'en-tête HSTS des pages arrive avec le correctif applicatif, au GO `main` (production et HTTPS uniquement).
- `includeSubDomains` est envoyé. Avant le GO, vérifier que **tous** les sous-domaines de `leezr.com` servent un HTTPS valide. Aujourd'hui `mail.leezr.com` ne le fait pas : corriger d'abord son certificat, ou retirer `includeSubDomains`.
- Ne jamais activer `preload`.

## 5. `mail.leezr.com`

- Dans ISPConfig, ajouter `mail.leezr.com` au certificat (alias du site ou certificat dédié du serveur de mail), ou régler les clients mail sur le nom réellement couvert par le certificat.
- Vérifier ensuite : `echo | openssl s_client -connect mail.leezr.com:443 -servername mail.leezr.com 2>/dev/null | openssl x509 -noout -subject -ext subjectAltName`.

## 6. Renouvellement Let's Encrypt

- Le renouvellement est fait par ISPConfig (acme.sh en root, chaque jour, puis rechargement d'Apache). Il est attendu vers le **15/12/2026**.
- Contrôle en lecture seule : `ls -l /root/.acme.sh/leezr.com*/`, la crontab root (`crontab -l | grep acme`), puis le journal `/root/.acme.sh/acme.sh.log`.
- Pas de renouvellement forcé ni de test contre le serveur de staging sur PROD : cela remplacerait le certificat en service.

## 7. Retour arrière

1. Décocher **Rewrite HTTP to HTTPS**, enregistrer, attendre la tâche ISPConfig.
2. En dernier recours : restaurer le vhost sauvegardé, puis `apache2ctl configtest && systemctl reload apache2`.
3. Revérifier avec les commandes du §3.

## 8. Exposition passée (lecture seule)

Compter, dans les journaux d'accès Apache, les requêtes `POST /login` et les réponses `Set-Cookie` reçues en HTTP sur le port 80. Aucune conclusion de compromission sans preuve. Si une exposition réelle est établie, l'invalidation des sessions est une décision du propriétaire.
