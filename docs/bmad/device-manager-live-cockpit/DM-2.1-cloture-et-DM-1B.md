# DM-2.1 — Clôture sécurité de l'authentification des appareils, et proposition DM-1B

**Date** : 2026-12-12 · **ADR** : ADR-967.2 · **Base** : revue ChatGPT de DM-2 (commit ffb05f94), « GO DM-2.1 ».

## 1. Remarques de ChatGPT confrontées au code

| Remarque | Constat dans le code | Suite donnée |
|---|---|---|
| 2.a — Origin / Sec-Fetch-* ne peuvent pas être la seule source d'autorité | Juste : le mode était recalculé à chaque requête à partir des en-têtes | **Corrigé** : `DeviceAuthMode` (`browser_cookie` / `native_bearer`) est figé au démarrage de l'appairage, confirmé explicitement par l'approbateur (champ `auth_mode` obligatoire), puis porté par l'appareil et par chaque jeton. Une requête dont le transport diffère du mode est refusée (`auth_mode_mismatch`), et le jeton n'est pas consommé. |
| 3.1 — droits modifiés entre l'approbation et l'échange | **Défaut confirmé** : `exchange()` émettait les jetons sur la seule base de `approved_grant` | **Corrigé** : `DeviceCoverage::grantStillValid` est vérifié dans la transaction d'échange (application déclarée, responsable existant et actif, toutes les capacités couvertes). En cas d'échec, l'appairage est refusé, l'audit est fait par l'acteur system (`grant_no_longer_covered`) et aucun appareil n'est créé. Même vérification à chaque rafraîchissement (`deviceStillValid`). |
| 3.2 — un ancien secret ne doit pas suspendre un appareil réappairé | **Défaut confirmé** : `refresh()` testait `used_at` avant `revoked_at`. Un jeton consommé d'une famille close suspendait le nouvel appareil | **Corrigé** : famille close (jeton révoqué) ou expirée → refus seul, sans suspension. Seul un jeton consommé d'une famille **vivante** déclenche la suspension. |
| 3.3 — concurrence sur MySQL | Non vérifiable sans base MySQL autorisée | **Scripts prêts** : `tests/concurrency/device-race.sh` (convention ADR-962.39). Six scénarios, deux processus PHP indépendants synchronisés sur un même instant, trois tours chacun. Répétition réussie sur SQLite jetable (validité des scripts seulement). **Exécution réelle en attente** de la base `leezr_live_cockpit`. |
| 3.4 — rejeu TOTP | Préexistant (`TwoFactorService`) | **Transmis à Claude Code 1**, qui le traite dans un lot dédié (RFC 6238 §5.2). |
| 3.5 — Node 22 pour Modern Web Guidance | Seul Node 20.20 est installé ; ni nvm, ni fnm, ni volta | **Bloqué** : installer un Node 22 isolé revient à télécharger et exécuter un binaire. C'est au propriétaire de le faire (voir §4). |
| Codes d'erreur fonctionnels (b) | 401 `invalid_token`, 403 `insufficient_capability`, 403 module.active, 429 existants | Un appareil suspendu ou révoqué reçoit aujourd'hui 401 `invalid_token`. Distinguer `device_suspended` / `device_revoked` révélerait l'état à un porteur de jeton périmé. **Proposé pour DM-1B** (le heartbeat renverra l'état administratif à l'appareil authentifié), pas fait ici. |

## 2. Règles des familles de jetons (définitives)

| Jeton présenté | Résultat |
|---|---|
| Inconnu, mauvais préfixe | `invalid_grant` |
| Transport différent du mode de la famille | `auth_mode_mismatch`, jeton non consommé |
| Famille close (suspension, révocation, remplacement par réappairage) | `invalid_grant`, **sans suspension** |
| Famille expirée (365 j) | `invalid_grant`, sans suspension |
| Consommé, famille vivante | `token_reused`, suspension par system, alerte critique `device.refresh_reuse` |
| Appareil inutilisable, droits du responsable insuffisants, application retirée | `invalid_grant` |
| Sinon | Rotation : nouveau couple dans la même famille ; les jetons d'accès antérieurs sont coupés |

**Rétention** : les empreintes consommées sont gardées tant que leur famille vit (`family_expires_at`), puis purgées après le délai de rétention. La planification de la purge relève de DM-1B.

**Ordre des verrous** : appairage → appareil → jetons, dans l'échange, la rotation, la suspension et la révocation.

## 3. Proposition DM-1B — heartbeat, présence, historique, rétention (à valider, non démarré)

1. **Heartbeat** : `POST /api/device/heartbeat` (`device.auth:device.heartbeat`), avec `app_version`, uptime, écran actif et charge facultatifs, bornés.
   - Écriture **au plus une fois toutes les 30 s par appareil** : `last_seen_at`, `last_ip`, `app_version` en `saveQuietly`. Les battements plus rapprochés répondent 200 sans écriture.
   - La réponse renvoie `config_version` (le contenu reste en DM-4) et l'état administratif.
2. **Présence calculée, jamais stockée** :
   - en ligne : moins de 90 s ;
   - instable : de 90 s à moins de 5 min ;
   - hors ligne : 5 min ou plus ;
   - inconnue : aucun heartbeat.

   Elle est indépendante de `status`. Elle est calculée à la lecture (`DevicePresence::of`), ce qui ne coûte aucune écriture.
3. **Historique** : `platform_device_sessions` est déjà en place.
   - Une session est ouverte par famille de jetons.
   - Elle est fermée sur rotation de famille, suspension, révocation ou réappairage (déjà fait), et désormais aussi sur un **silence de plus de 5 min** (fermeture paresseuse au heartbeat suivant ou par la tâche planifiée).
4. **Rétention** : commande `devices:prune`, quotidienne, déclarée dans l'inventaire du scheduler (ADR existant). Durées, toutes configurables :
   - appairages expirés : 7 j ;
   - sessions closes : 180 j ;
   - jetons : famille expirée ou appareil révoqué depuis plus de 30 j.

   Elle travaille par lots de 1 000 et ne touche jamais un jeton d'une famille vivante. Une course entre purge et rotation est ajoutée à `device-race.sh`.
5. **Alertes de disponibilité** : `device.offline` (sévérité moyenne) pour un appareil actif hors ligne depuis plus de N minutes, configurable par appareil plus tard (DM-4). Elle est levée par la tâche planifiée via `SecurityDetector` / `AlertTypeRegistry`, après annonce à Claude Code 1, avec une seule alerte par épisode.
6. **Coût** : par appareil, une écriture par 30 s au plus et une lecture de jeton par requête. La tâche planifiée fait une requête indexée (`status`, `last_seen_at`) : index à ajouter.
7. **Hors périmètre** : configuration distante et ETag (DM-4), écrans (DM-3), métriques Live Cockpit (LC-x).

## 4. Ce qui attend le propriétaire

- **Base `leezr_live_cockpit` et fichier d'environnement du worktree** : c'est la deuxième mission sans recette réelle. Commande à lancer, une fois la base disponible : `RACE_DB=leezr_live_cockpit tests/concurrency/device-race.sh`.
- **Node 22 isolé**, pour Modern Web Guidance : par exemple `brew install node@22`, sans le lier (`brew unlink`), ou un gestionnaire de versions. Sans cela, le client web de DM-3 ne pourra pas consulter le guide.
- Les cinq décisions de DM-0 §9.
