# LC-2 + LC-3 : environnement de la recette commune (Reverb réel, local)

But : tester le Command Center sur un **vrai** transport WebSocket, sans DEV ni PROD.

Cette recette tourne uniquement sur le clone marqué `leezr_recipe_dm3`. Le serveur de recette nginx écoute en HTTPS sur 8967, et la recette refuse de tourner ailleurs.

## Éléments

| Élément | Valeur locale |
|---|---|
| Reverb | `php artisan reverb:start --host=127.0.0.1 --port=8969`, en loopback uniquement |
| Proxy WSS | `server { listen 127.0.0.1:8968 ssl; location / { proxy_pass http://127.0.0.1:8969; Upgrade/Connection; } }`, avec le même certificat local que la recette |
| Diffusion côté serveur | `BROADCAST_CONNECTION=reverb`, `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8969`, `REVERB_SCHEME=http` |
| Application Reverb | `REVERB_APP_ID` / `REVERB_APP_KEY` / `REVERB_APP_SECRET` générés pour la recette, jamais réutilisés ailleurs |
| Origines | `REVERB_ALLOWED_ORIGINS=localhost` |
| Point d'accès client (servi par l'API) | `LIVE_COCKPIT_REALTIME=true`, `LIVE_COCKPIT_WS_HOST=localhost`, `LIVE_COCKPIT_WS_PORT=8968`, `LIVE_COCKPIT_WS_SCHEME=https` |
| Battement | boucle `php artisan cockpit:refresh` toutes les 15 s, comme le planificateur (synchrone) |

## Scénarios (`tests/e2e/adr96710-command-center.spec.js`)

1. **Écran appairé** : il devient le Command Center.
   - LIVE seulement sur le transport réel.
   - Horloge à la seconde.
   - Les vues sont limitées aux indicateurs attribués, avec rotation.
   - Aucune commande de simulation.
2. **Paiement réel** : signal, valeur relue, célébration.
   - Un seul fait affiché, même après une réconciliation par polling.
   - Aucun nom d'entreprise à l'écran.
3. **Nouvelle entreprise** : célébration, puis aucun rejeu après rechargement.
4. **Coupure réseau** :
   - jamais de faux LIVE ;
   - le fait survenu pendant la coupure est rattrapé par le curseur ;
   - retour au temps réel.
5. **Reverb gelé** (`kill -STOP`) :
   - repli en polling, affiché comme tel ;
   - les faits arrivent quand même ;
   - LIVE revient après reprise.
6. **Permissions** :
   - un téléphone qui n'a que des indicateurs d'entreprises ne reçoit jamais un fait de facturation ;
   - un droit retiré prend effet dès la lecture suivante ;
   - mouvement réduit et format téléphone vérifiés.
7. **Charge** : 200 factures réelles émises à 250 ms d'intervalle, deux écrans LIVE.
   - Latence mesurée de la validation métier jusqu'à l'écran : p50, p95, p99 et max, consignés dans `e2e-lc23/latency.json`.
   - Exigence : p95 < 1 s.

Les captures sont enregistrées dans `docs/bmad/device-manager-live-cockpit/e2e-lc23/`.
