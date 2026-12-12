# DM-2 — Appairage, authentification machine, rotation, révocation : mandat et confrontation

> Revue ChatGPT de DM-1A (2026-12-12) : **DM-1A validé sur rapport**, **GO conditionnel pour DM-2** en développement local. Pas de GO production.
> Les cinq décisions du propriétaire (DM-0 §9) restent ouvertes.

## 1. Remarques sur DM-1A, confrontées au code

| Remarque | Vérification | Suite |
|---|---|---|
| Une suspension révoque tous les jetons : un `suspended → active` seul ne permet pas à l'appareil de se reconnecter | exact (`DeviceLifecycle::transition`, coupure des jetons) | **réappairage d'un appareil existant** en DM-2 : même `public_id`, historique, nom et configuration (sous revalidation des droits) ; `revoked` reste terminal |
| Purger les jetons 30 j après révocation empêche de détecter une réutilisation tardive | exact (`DeviceRetention` purge `revoked_at` > 30 j) | les empreintes des jetons consommés restent **tant que leur famille est active** ; la purge porte sur les familles closes |
| `DeviceLifecycle` déduit l'opérateur de la requête HTTP quand l'acteur vaut `null` | exact : hors HTTP, `AuditLogger` (singleton) ne voit personne, et dans un processus longue durée il pourrait voir le mauvais acteur | **contexte d'acteur explicite et obligatoire** (type + identifiant) |
| Les 17 échecs d'environnement doivent être résolus avant la validation finale | reproduits sur `c1a56848` | à lever dès que le fichier d'environnement du worktree et le build Vite existent |

## 2. Amendements retenus pour DM-2

- **Rotation et compromission**
  - Rotation atomique.
  - Une réutilisation déclenche, sous verrou : suspension de sécurité, révocation de tous les jetons, fermeture des sessions, alerte, audit avec acteur `system`.
  - Jamais de retour automatique à l'état actif. Pas de fenêtre de tolérance en V1.
  - Renouvellement **single-flight** côté client, y compris entre onglets.
  - Scénarios documentés : deux onglets, réponse perdue, nouvel essai après coupure, deux processus.
- **RBAC**
  - Réévaluation proactive : retrait de droit, désactivation ou suppression de l'approbateur.
  - Contrôle des capacités **à chaque autorisation**, même si un événement a été perdu.
  - Refus si le module ou l'application est désactivé.
  - Transfert de responsabilité explicite et audité.
  - Aucun rétablissement automatique.
- **Second facteur frais** :
  - exigé pour approuver, réactiver, réappairer, révoquer, augmenter des capacités et transférer la responsabilité ;
  - non exigé pour une suspension manuelle (mesure conservatoire), le refus d'un appairage ou une suspension automatique (acteur système).
- **Web**
  - Cookie de rafraîchissement `HttpOnly`, `Secure`, `SameSite=Strict`, sans `Domain`, chemin limité.
  - Contrôle d'`Origin` et anti-CSRF dédié. Jeton d'accès en mémoire.
  - Aucune session Laravel dans la chaîne des appareils.
  - Pas de jeton de rafraîchissement dans le JSON d'un navigateur.
  - **Le type déclaré par le client n'est pas une preuve** : la séparation entre mode navigateur et mode natif est testée.
  - `Cache-Control: no-store` sur les réponses sensibles. Aucun secret dans les URL ni dans les journaux.
- **Paramètres** (configurables) :
  - code d'appairage : 10 min ;
  - intervalle de polling : 5 s ;
  - jeton d'accès : 15 min ;
  - jeton de rafraîchissement : **30 j d'inactivité** ;
  - famille de jetons : **365 j au maximum**.
- **Transactions**
  - Consommation du code, création ou rattachement de l'appareil et émission des jetons dans **une seule transaction**.
  - **Ordre de verrouillage documenté** (appairage → appareil → jetons) pour l'appairage, le rafraîchissement, la suspension et la révocation.
  - Tests de concurrence **sur MySQL**.
- **RFC 8628**
  - États et erreurs du protocole, avec `slow_down` qui augmente l'intervalle.
  - Limiteurs sur les demandes anonymes et sur les essais de code.
  - Vérification physique du code par l'opérateur.
  - Le QR ne contient ni `device_code` ni secret permanent.
- **Modern Web Guidance** consulté avant toute implémentation web : cookies, CSRF, coordination entre onglets.

## 3. Coordination à annoncer à Claude Code 1 avant écriture

- `bootstrap/app.php` et le nouveau `routes/device.php`.
- Les groupes de routes de `routes/platform.php`.
- `AlertTypeRegistry`.
- Les points d'accroche dans Roles et Users pour la réévaluation.
- `AuditLogger`, si le contexte d'acteur l'exige.
- Le catalogue de permissions.
- Les migrations complémentaires (paramètres de famille, responsable courant de l'appareil).

## 4. Recette

Elle couvre les critères DM-2 initiaux et la grille de la revue :

- **Appairage**
  - approbations simultanées ;
  - double échange ;
  - expiration entre l'approbation et l'échange ;
  - échec transactionnel ;
  - contournement navigateur → natif.
- **Sécurité**
  - rafraîchissements concurrents ;
  - réutilisation tardive ;
  - rafraîchissement après révocation ;
  - course entre rafraîchissement et suspension ;
  - tentative CSRF ;
  - module désactivé ;
  - aucun secret dans les réponses ni dans les journaux.
- **RBAC**
  - retrait de droit sans événement reçu ;
  - approbateur supprimé ou désactivé ;
  - transfert de responsabilité ;
  - réactivation refusée sans second facteur ;
  - réappairage sans doublon ;
  - révocation irréversible.
- **Infrastructure**
  - acteur système explicite ;
  - concurrence sur MySQL réel ;
  - aucune régression Platform ni Company ;
  - opérateur qui n'est pas super_admin.

**Blocage connu** : la base de travail `leezr_live_cockpit` reste inutilisable tant que le propriétaire n'a pas créé le fichier d'environnement du worktree. Sans elle, les recettes MySQL et deux navigateurs seront listées comme **non exécutées**. Elles ne seront pas contournées.

## 5. Livrables

- Commits locaux et ADR-967.x.
- Contrats JSON et erreurs.
- Séquences de l'appairage et du rafraîchissement.
- Matrice des droits et du second facteur.
- Résultats détaillés, rapport de recette ou liste des blocages.
- Risques résiduels.
- Proposition DM-1B.

Bilan à soumettre à ChatGPT avant toute nouvelle phase.
