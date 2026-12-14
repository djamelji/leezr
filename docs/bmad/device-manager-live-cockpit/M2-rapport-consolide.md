# Mission 2 — Rapport consolidé (CC2)

Cadre : mandat d'autonomie du propriétaire, ChatGPT comme architecte. Aucune intervention PROD, aucune donnée métier supprimée, aucun secret touché, pas de Mission 3. **La validation esthétique finale appartient au propriétaire : rien n'est considéré comme accepté.**

# A. Reproduction stricte de la maquette (13 décembre 2026, après la non-validation esthétique)

Directive : `M2-reproduction-stricte.md`. Référence : `reference-maquette/maquette.html`.

## A1. Commits (séparés comme demandé)

| Commit | Contenu |
|---|---|
| Reproduction graphique | Valeurs CSS exactes de la maquette (unité `--u` = 1 px de la maquette, mise à l'échelle par container queries), animations lcSlide, lcPop, lcFall, lcBar, lcDraw, lcProgress, lcPulse ; 5 scènes (vue d'ensemble, graphique, activité, célébration client, célébration paiement) ; pages de 4 tuiles ; portrait sur une colonne ; personnalisation, PWA et plein écran conservés |
| Nouveaux indicateurs | `billing.collected_daily_30d` (encaissements par jour local sur 30 jours, cumul, variation vs les 30 jours précédents, devises jamais mélangées) ; `users.logins_hourly_24h` (« CONNEXIONS / HEURE », jamais des personnes distinctes) ; index `company_audit_logs (action, created_at)` |
| Confidentialité des célébrations | Nom commercial et plan/périodicité : deux capacités distinctes, désactivées par défaut, étendues seulement avec une authentification forte récente, jamais par un profil ; ajoutés par le serveur **à la lecture**, jamais dans le journal ni dans un signal Reverb ; retrait = scène interrompue, file purgée ; aucune adresse, e-mail ni téléphone ; pas de « Nouveau MRR » |
| Garde d'isolation | La lecture Platform des détails est revue et ajoutée à la liste autorisée de la garde tenant (ADR-733.2), avec sa justification |
| Recettes et preuves visuelles | Comparaison avec la maquette, recettes mises à jour, captures |

« Sessions récemment actives » : `last_activity` est aussi alimenté par des requêtes automatiques, donc la scène dit « sessions récemment actives · 5 min », jamais « en ligne ». `users.human_presence` est inchangé.

Calculs financiers : coordonnés avec CC1 (aucun recouvrement : CC1 ne touche ni au grand livre des encaissements ni à `company_audit_logs`).

## A2. Résultats

| Preuve | Résultat |
|---|---|
| Suite PHP SQLite (état intégré sur dev e664759c de CC1) | 6465 tests, 0 échec (8 ignorés) |
| Suite PHP MySQL (état intégré) | 6465 tests, 0 échec (3 ignorés), 35 min |
| JavaScript | 116/116 |
| Build | OK |
| Recette immersive (MySQL, écritures réelles, Reverb réel) | 12/12, endurance 200 rotations comprise |
| Recette Command Center LC-3 | 9/9, coupure Reverb comprise (processus gelé puis repris : repli sur l'actualisation périodique annoncé, faits toujours reçus, retour en temps réel) |
| Recette configuration distante | 4/4 |
| Recette espace Live Cockpit | 7/7 (attentes mises à jour : section « Profils » de LC-4 ; une extension accepte l'authentification forte récente de Mission 2) |
| Recette ADR-967.8 (`adr9678`) | 7/7 sur un serveur de recette qui **n'offre pas** le temps réel (`LIVE_COCKPIT_REALTIME=false` passé par le serveur web) : actualisation périodique annoncée, jamais « LIVE ». Au premier passage, le scénario 6 a échoué une fois : après le retrait d'un droit à l'opérateur de l'écran A, le jeton de rafraîchissement du **téléphone** (non concerné) a été refusé, sans suspension côté serveur. Le passage suivant est vert. Course intermittente dans l'authentification des appareils (Device Manager, hors de ce lot) : signalée, non masquée. |
| Comparaison avec la maquette | 4/4 formats |
| Isolation tenant des détails | Chaque fait ne lit que son type d'entité ; l'abonnement d'un paiement n'est lu que s'il appartient à la société du paiement (test dédié) |

## A3. Comparaison et vidéos

Méthode, mesures et tableau des écarts : `comparaison-maquette/README.md` (côte à côte, superposition, différence, `mesures.json`). Les fixtures ne vivent que dans le navigateur de test.

Au format de référence (768), part des pixels différents : vue d'ensemble 10,8 %, graphique 8 %, activité 11,6 % (22,5 % avant correction de la hauteur des barres), client 7,2 %, paiement 6 %. Le reste vient des écarts nécessaires (boutons, transport, libellés, données réelles), de l'horloge et de la phase de la barre de progression.

Vidéos (hors dépôt, à cause du poids) :

```
open /Users/djamel/Sites/leezr-live-cockpit/docs/bmad/device-manager-live-cockpit/comparaison-maquette/videos/reference-768.webm
open /Users/djamel/Sites/leezr-live-cockpit/docs/bmad/device-manager-live-cockpit/comparaison-maquette/videos/tv-1920.webm
open /Users/djamel/Sites/leezr-live-cockpit/docs/bmad/device-manager-live-cockpit/comparaison-maquette/videos/iphone-portrait.webm
open /Users/djamel/Sites/leezr-live-cockpit/docs/bmad/device-manager-live-cockpit/comparaison-maquette/videos/tablette-portrait.webm
open /Users/djamel/Sites/leezr-live-cockpit/docs/bmad/device-manager-live-cockpit/e2e-immersive/videos
```

Le dernier dossier contient les recettes réelles (inscription et paiement réels, rafales, retrait de permission, tailles, orientation, mouvement réduit, pages Finance).

## A4. Écarts restants

Voir le tableau de `comparaison-maquette/README.md` : 15 écarts, chacun classé (nécessaire, adaptation, fidélité) avec sa justification. Aucun n'est accepté d'office.

## A5. Recette sur le vrai DEV (5acaac4a)

Faite dans l'aperçu réel du profil « Recette LC-4 » (droits de l'opérateur, données réelles) : https://dev.leezr.com/platform/live-cockpit/profiles

Ce qui fonctionne :
- les cinq types de scène, avec les vraies données ;
- la pagination par 4 (Finance et Systèmes en plusieurs pages, 15 scènes) ;
- Tendances : cumul réel sur 30 jours, sans variation puisque la période précédente est nulle ;
- Activité ;
- les formats paysage et portrait ;
- l'actualisation périodique, annoncée comme telle.

Défauts trouvés sur DEV, corrigés et prouvés en recette :
- « · temps réel » s'affichait sous les scènes alors que l'écran était en actualisation périodique (contraire à LC-2). Le suffixe suit maintenant l'état réel de la connexion. La recette de coupure Reverb le vérifie.
- « Entreprises par statut » était écrit en un seul texte géant (« actives 6 »). Chaque chiffre a maintenant le style de la maquette, avec son statut en petit à côté.
- « ↗ 0 % » apparaissait en vert. Une variation qui s'arrondit à 0 % est neutre (→, en violet).
- Activité : des heures toutes à zéro donnaient un graphique vide. Un zéro mesuré est maintenant une fine barre à la base ; une heure non mesurée n'a pas de barre.
- Portrait : le statut passe sous le logo au lieu de réduire « PLATFORM COMMAND CENTER » à trois lignes.

Environnement de recette : un serveur Reverb local qui tourne depuis des heures, après un gel suivi d'une reprise, a fait échouer deux scénarios temps réel (coupure réseau non détectée, poussée de configuration non reçue). Après redémarrage, LC-3 passe à 9/9 et la comparaison à 4/4. Aucun lien avec le code.

## A6. Troisième revue du propriétaire sur son iPhone (« non vraiment pas »)

Diagnostic (appareil réel « Browser · iPhone », lu sur DEV) : 4 capacités seulement — appareils en ligne, sessions Platform, facturé HT 30 jours, taux de résiliation. Aucun indicateur phare sauf « Appareils en ligne », aucune série horaire. Chaque vue devenait une page de 1 ou 2 cartes étirées sur tout l'écran : une carte géante autour d'un petit chiffre. Capture « avant » : `comparaison-iphone/avant-dev-5acaac4a-apercu-iphone.png`.

Corrigé (commits b9e0f724, 6edefed3 et suivant) :
- compositions selon le nombre d'indicateurs sur la page : 1 = chiffre monumental centré, sans carte ; 2 = deux grands chiffres ; 3 = un grand et deux ; 4 = la grille 2×2 de la maquette. En portrait, une colonne. La taille du chiffre suit aussi sa longueur : il ne déborde jamais ;
- un écran avec peu d'indicateurs phares complète l'accueil avec ses autres chiffres (jamais les sessions) ; une vue qui ne ferait que répéter l'accueil n'est pas affichée ;
- commandes masquées sur un écran que personne ne touche ; elles apparaissent au toucher, à la souris ou au clavier, puis se masquent après 4 s ; 44 px au doigt ; pause, vues, son et plein écran inchangés ;
- cadre décoratif supprimé : bord à bord, zones sûres iOS conservées ;
- son à débloquer ou écran à garder allumé : mention discrète dans la ligne d'état ;
- les raisons « non mesuré » sont des phrases lisibles, plus des majuscules ;
- libellés : « Sessions Platform / entreprises récemment actives » remplacent « Sessions HTTP » (les définitions disent toujours que ce n'est pas une présence humaine).

Preuve : recette `tests/e2e/m2-iphone-compositions.spec.js`, avec les 4 capacités exactes de l'iPhone puis 1, 2 et 3 indicateurs, en portrait 390×844 et paysage 844×390, sur les vraies valeurs du clone (aucune donnée inventée). Elle vérifie : pas de défilement, aucun chiffre qui déborde, commandes invisibles au repos. 4/4. Captures `comparaison-iphone/apres-*.png`, mesures `comparaison-iphone/mesures.json`.

Limites honnêtes :
- Chrome n'émule pas les encoches iOS : les zones sûres et le mode PWA autonome se vérifient seulement sur l'iPhone ;
- la validation esthétique reste celle du propriétaire, sur son iPhone.

## A7. P0 Device Manager : refus intermittent du jeton de rafraîchissement

Ce n'est pas une course. La recette ADR-967.8 donnait au téléphone « non concerné » l'indicateur trials.in_progress, protégé par view_billing. Retirer view_billing le rendait légitimement non couvert : requête refusée (401), puis refresh invalid_grant, sans détection de rejeu ni suspension (ADR-967.1). L'échec dépendait du moment où le téléphone interrogeait le serveur.

Correctif : la recette ne donne au téléphone que des indicateurs protégés par view_companies, et vérifie après un rechargement complet puis 20 s plus tard. Nouveau test déterministe `tests/Feature/DeviceCoverageIsolationTest.php` (2 tests, 90 assertions) : 25/25 SQLite, 10/10 MySQL. Protection anti-rejeu intacte.

Question produit ouverte (non tranchée) : perdre la couverture d'un seul indicateur refuse l'appareil entier, plutôt que de retirer seulement cet indicateur.

## A8. Multi-devises : option A retenue par l'architecte, implémentée (`a5ec9fdf`)

Aujourd'hui : un indicateur monétaire en plusieurs devises s'affiche en un seul chiffre joint (« 115 € · 40 $ »). Aucune conversion, aucune addition : c'est juste, mais illisible en grand et cela casse les compositions.

Proposition A (recommandée) — une carte par devise :
- un indicateur monétaire avec N devises devient N chiffres, libellés « Facturé HT · EUR », « Facturé HT · USD » ;
- ils entrent dans les compositions 1/2/3/4 comme n'importe quel chiffre ;
- jamais de total toutes devises, jamais de taux de change ;
- purement d'affichage, sans nouvelle architecture finance.

Proposition B — une scène par devise :
- la rotation passe par « EUR », puis « USD », chaque scène regroupant les indicateurs de cette devise ;
- plus lisible pour un mur avec beaucoup d'indicateurs financiers, mais elle allonge la rotation.

Proposition C — une devise choisie dans le profil d'affichage :
- l'écran n'affiche que cette devise, et dit explicitement qu'il ignore les autres ;
- c'est le plus simple, mais l'information est partielle.

Recommandation : A par défaut, et C comme option du profil si le propriétaire veut un écran mono-devise.

Implémenté (option A arbitrée) :
- une valeur par devise, intégrée aux compositions ;
- pages de 4 chiffres au plus ;
- le profil choisit les devises affichées (toutes par défaut, codes ISO 4217, 20 au plus) ;
- une courbe par devise sur 30 jours, chacune avec sa propre échelle ;
- jamais de somme, jamais de conversion.

## A9. Smart TV réelle du propriétaire : non validée — correctifs P0 (local, non publié)

Constat du propriétaire : un bandeau fin en haut, un chiffre minuscule, le reste blanc. Une fois paramétrée, la TV n'a aucun profil.

Cause probable :
- le navigateur intégré de la TV (« Linux armv7l », sans `userAgentData`) exécute l'application ;
- mais il ignore les container queries (`cqi`/`cqb`, `@container`), `dvh` et `:has()` ;
- la hauteur, l'unité de taille et la mise en page portrait tombaient toutes.

Correctif `8362bbdb` (amélioration progressive, détection de capacités et non de l'UA) :
- le composant mesure sa propre boîte (ResizeObserver, resize, orientationchange) et fixe l'unité en px et la classe portrait ;
- le CSS moderne n'affine que sous `@supports (width: 1cqi)` ;
- `100vh` avant `100dvh` ;
- fond sombre sur toute la page `/display` ;
- `transform` au lieu de `translate` ;
- plus de `:has()`.

Diagnostic : l'écran remonte son vrai navigateur dans le heartbeat (UA, fenêtre, DPR, fonctionnalités manquantes — borné, informatif). C'est visible dans la fiche appareil › Télémétrie.

Recette `m2-tv-legacy` :
- Chrome privé de ces fonctionnalités : règles retirées au parsing, `CSS.supports` répond non ;
- un indicateur en 1920×1080 et en 1280×720 ;
- la configuration iPhone exacte en portrait et en paysage ;
- vérifié : plein écran, fond sombre, aucun défilement, aucun débordement, héros au-delà de 25 % de la hauteur ;
- captures dans `comparaison-tv/`.

C'est une simulation. La preuve réelle reste le rendu sur la TV du propriétaire et sa télémétrie après déploiement.

Profil à l'appairage, profils natifs (`932b5d6c`) :
- l'appairage se fait en une opération : nom, application, profil (Command Center — Standard présélectionné), indicateurs, 2FA ;
- le profil voyage dans la grant d'approbation et s'applique dès la création de l'appareil ;
- profils natifs : Standard, Finance, Commercial, Activité, Infrastructure ; non supprimables, non renommables, présentation éditable.

Un profil n'accorde aucun droit :
- ses indicateurs recommandés ne sont cochés que sur action de l'opérateur, et seulement ceux qu'il peut accorder ;
- ils sont validés avec le reste ;
- un profil inconnu ou destiné à une autre application refuse l'approbation.

Administration depuis la liste des appareils :
- colonnes Profil et Configuration ;
- raccourcis : modifier le profil, modifier le contenu, état de la configuration, aperçu.

## A10. Mandat final de clôture Mission 2 (14 décembre 2026)

Publié sur DEV : `0b006259` (https://dev.leezr.com), Build & Deploy 49182738845 vert.
CI complète 49182738798 sur ce SHA : PHPUnit MariaDB vert, PHPUnit SQLite vert, JS vert.
C'est le premier résultat MariaDB complet de la série : il couvre aussi `990b1e26` et le P3 de CC1.

### Commits (un par lot)

| Lot | Commit | Contenu |
|---|---|---|
| 1 | `7fb8b986` | Section « Célébrations » du profil : types mis en scène, durée 3 à 20 s ; animation et son réutilisent les réglages existants ; surcharge par écran ; aperçu réel dans l'éditeur |
| 1 | `f0928f9c` | Tolérance de célébration en polling plafonnée à 30 s (un intervalle long ne célèbre jamais un fait ancien) ; c'était aussi la cause du blocage du job CI JS |
| 2 | `58b93e01` | Mouvements du jour sous les compteurs, par nature : créées, activées, suspensions, inscrits, abonnements activés, résiliations |
| 3 | `01de1260`, `3e6efa4c` | ADR-967.15, retrait granulaire (cherry-pick de `4af2f066`) ; test : la perte de `view_billing` retire les célébrations de paiement, garde celles des nouvelles entreprises |
| 4 | `a5ec9fdf` (antérieur) | Multi-devises option A, déjà livrée ; rien à ajouter |
| 5 | `883e0754` | Batterie : niveau, en charge, source, horodatage serveur, mesure périmée, alertes faible et critique |
| 6 | — | Raccourcis iOS : annulé par le propriétaire |
| — | `0b006259` | Correctif propriétaire : l'aperçu de l'appareil compose exactement comme l'écran |

### Décisions de réalisation

**Célébrations.**
- Recevoir un événement reste une capacité de l'écran.
- Le profil ne décide que de la mise en scène. Il n'accorde jamais rien : test PHPUnit.
- Les scènes de démonstration n'existent qu'en aperçu.

**Mouvements du jour.**
- Ce sont des comptes d'événements, jamais une variation nette du stock.
- Sources canoniques :
  - `companies.created_at` ;
  - audit plateforme `company.suspended` et `company.reactivated` ;
  - journal `subscription_lifecycle_events` (activated, converted, reactivated, suspended, cancelled hors essai abandonné) ;
  - `users.created_at`.
- « Aujourd'hui » commence à minuit dans le fuseau du marché déclaré par défaut, sinon dans celui du cockpit.
- Toutes les natures sont calculées une seule fois pour la plateforme et mises en cache 30 s sous la clé du jour. Le cache est partagé par tous les compteurs et tous les écrans.
- Chaque valeur porte son jour : après minuit, la valeur de la veille n'est plus affichée.
- Une source illisible n'affiche rien, jamais un zéro.

**Batterie.**
- On n'affiche que ce que l'appareil mesure. « En charge » n'est plus converti en « secteur ».
- Le contrat est extensible : `battery_source` vaut web, native ou esp32.
- Alertes :
  - uniquement hors charge et sur une mesure fraîche (heartbeat écrit) ;
  - une seule ouverte par appareil, la plus grave remplace la plus légère ;
  - résolution automatique ;
  - charge inconnue : ni alerte ni résolution.

**Aperçu de l'appareil (constat du propriétaire).**
- Avant : l'aperçu prenait l'ordre alphabétique des capacités et la présentation par défaut.
- Il lit désormais la présentation effective de l'écran et ordonne comme `DeviceCockpitController`.
- Vérifié sur DEV pour la TV du propriétaire : « Créances clients » en grand, « Entreprises actives » et « Nouvelles entreprises » à droite, comme sur la TV.

### Qualification (lot 7)

Locale :
- PHPUnit Invariant/Architecture/Boundary/Cockpit/Device/Supervision/Alert : 343 passés ;
- `M2DailyMovementsTest` : 5 ;
- `Adr96711RemoteConfigurationTest` : 12 ;
- `DeviceCoverageIsolationTest` : 9 ;
- JS : 120/120 ;
- build Vite : OK ;
- aucune nouvelle migration.

Recettes Playwright sur la base de recette MySQL :

| Recette | Résultat | Couverture |
|---|---|---|
| `m2-tv-legacy` | 4/4 | TV legacy et webOS, iPhone portrait et paysage, aperçu du profil, célébration en polling, « +N » |
| `adr96710-command-center` (LC-2.3) | 9/9 | Célébration une seule fois, pas de rejeu après rechargement, coupure et reprise réseau, Reverb arrêté puis rétabli, permissions, 200 événements sur trois écrans, journal MySQL concurrent, suspension iPhone |
| `adr9678-device-cockpit` | 7/7 | Rejouée avec un serveur **configuré sans Reverb** (`LIVE_COCKPIT_REALTIME=false` côté serveur), à ne pas confondre avec Reverb configuré mais arrêté (scénario 5 ci-dessus) ; inclut le retrait granulaire |
| `m2-remote-config` | 4/4 | Configuration distante, profils |
| `m2-iphone-compositions` | 5/5 | Compositions adaptatives, multi-devises |
| `m2-immersive` | 12/12 | Scènes, endurance (34,6 min) |
| `adr9676-live-cockpit` | 4/4 | Indicateurs |

Latence (200 factures, Reverb, en local) :
- TV : p50 207 ms, p95 393 ms, p99 404 ms, max 416 ms ;
- portable : p50 197 ms, p95 387 ms, p99 398 ms, max 422 ms.

Captures : `comparaison-tv/`, dont `profil-celebrations-apercu-*` et `tv-polling-*`, `e2e-lc23/` et `e2e-m2/`.

### Limites matérielles et réserves

- **Batterie.** L'API n'est exposée que par les navigateurs Chromium. Safari (iPhone) et Firefox ne transmettent rien : la fiche affiche « — ». La TV LG du propriétaire déclare 100 % en charge (valeur du navigateur intégré, non vérifiable). Le niveau réel d'un iPhone nécessiterait une application native : hors périmètre.
- **Reverb distant.** La TV du propriétaire fonctionne en polling (15 s), car le WebSocket échoue sur DEV. Les célébrations et les « +N » y fonctionnent, vérifié par le propriétaire.
- **Validation finale du propriétaire.** Elle n'est pas acquise : rendu sur sa TV et son iPhone après ces publications.
- **Entreprise de test.** « Célébration Test TV 3 » reste active sur DEV, en attente de l'ordre du propriétaire.
- **Avant toute PROD.** La qualification globale de dev (CC1 et CC2) reste requise. Aucune PROD.

### Vérifications finales demandées par l'architecte (gel fonctionnel)

**1. Analyse d'impact ADR-967.15 sur les appareils existants (DEV, 14 décembre 2026, après le déploiement de `0b006259`)**

Parc DEV :
- deux appareils actifs, tous deux Live Cockpit :
  - la TV du propriétaire, 13 capacités, en ligne ;
  - l'iPhone, 6 capacités ;
- un appareil révoqué.

L'audit plateforme ne contient aucun `device.capabilities_withdrawn` depuis le déploiement. Aucun appareil existant n'a perdu de capacité, car leurs responsables détiennent toujours les droits accordés.

Ce qui change pour un appareil existant :
- avant ADR-967.15, un droit métier perdu par son responsable refusait l'appareil entier (401, puis suspension) ;
- désormais, seules les capacités couvertes par ce droit sont retirées et l'appareil reste authentifié.

Ce qui ne change pas :
- la perte de l'autorisation fondamentale (application, responsable existant et actif) reste stricte ;
- aucune capacité n'est restaurée automatiquement ;
- l'anti-rejeu est intact.

Aucune migration, aucun réappairage nécessaire.

**2. L'aperçu reproduit chaque appareil (`0b006259`)**

L'aperçu de la fiche appareil lit, pour CET appareil :
- ses capacités d'indicateurs ;
- ses capacités de célébration (les types qu'il reçoit) ;
- sa présentation effective (profil, puis ses surcharges ; `GET /devices/{id}/presentation`).

Il ordonne comme `DeviceCockpitController` :
- disposition de l'écran, puis ordre du registre ;
- masqués retirés ;
- `ordered`.

Il rend à la résolution déclarée par l'appareil (`telemetry.client.viewport`).

Seule différence assumée : les valeurs sont lues avec les droits de l'OPÉRATEUR qui regarde. Un indicateur qu'il ne peut pas voir est absent et compté (« N indicateurs masqués »). Ce n'est jamais une retransmission de l'écran.

Vérifié sur DEV pour la TV du propriétaire (1536×856, NetCast) : même composition que la TV. Tests JS `device-preview-arrange`.

**3. Temps réel sur DEV distant : diagnostic et prérequis**

Constat (14 décembre 2026) :
- `GET /api/platform/cockpit/events` sur DEV répond `transport: polling`, `realtime: null` : le serveur n'annonce pas de temps réel ;
- une requête WebSocket (Upgrade) sur `https://dev.leezr.com/app/...` est servie par Apache comme une page de l'application (200 text/html) : aucun proxy WebSocket, aucun processus Reverb ;
- ce n'est donc pas un défaut du client : la TV, l'iPhone et le portable passent correctement en polling (15 s), et les célébrations et les « +N » y fonctionnent.

Intégration de Reverb : **responsabilité de CC1** (infrastructure), par décision du propriétaire du 14 décembre 2026. CC2 lui a transmis les seuls prérequis **applicatifs** :
- noms des variables : `BROADCAST_CONNECTION`, `REVERB_*`, `LIVE_COCKPIT_WS_*`, et `LIVE_COCKPIT_REALTIME` en dernier ;
- protocole Pusher sur `wss://<hôte>/app/<clé>?protocol=7` ;
- canaux privés et leurs deux points d'autorisation (appareil, opérateur) ;
- publication synchrone ;
- processus `reverb:start` de longue durée, redémarré après chaque déploiement ;
- délai d'inactivité ≥ 120 s ;
- repli automatique au polling, et retour arrière par le drapeau.

CC2 n'impose aucune architecture serveur. La recette distante (`adr96710-command-center` contre DEV) sera rejouée à la demande de CC1.

Le code est prêt et qualifié en local (p95 393 ms).

**4. CI finale**

- `6b68dcc0` … `365017e0` (documentation, libellé « Célébrations », orientation) : un seul échec, MariaDB sur la CI 49190523764. C'était un aléa d'horloge dans le test Adr9673 (une seconde d'écart), sans défaut applicatif. Corrigé en `8de74186` (test uniquement).
- **Référence de clôture : `728aea90`** (inclut `8de74186` et P4 de CC1). Tests 49197773395 : MariaDB, SQLite et JS **verts**. Build & Deploy 49197773423 : **vert**. DEV sert `728aea90`.

**5. Clôture (14 décembre 2026)**

- **Mission 2 clôturée techniquement**, acceptée par ChatGPT. La **validation finale du propriétaire reste en attente** : elle n'est pas considérée comme acquise.
- **Suite :** Mission 3 (LC-6 + RC-1), puis la PROD (décision du propriétaire), puis LC-7 (natif, ESP32). Rien n'est démarré.
- **Reprise :**
  - worktree `leezr-live-cockpit`, branche `feature/device-manager-live-cockpit`, alignée sur `dev` ;
  - recettes sous `tests/e2e/` (`m2-*`, `adr967*`) ;
  - captures dans `comparaison-tv/` et `captures/` ;
  - fiche Reverb : `LC-2-reverb-fiche-deploiement.md`, prérequis applicatifs uniquement.
- **Données de test DEV conservées** : entreprise « Célébration Test TV 3 », active, à ne modifier qu'avec l'accord du propriétaire. Flotte : 2 appareils actifs et 1 révoqué.

# B. Historique : lot immersif précédent (nuit du 13 décembre 2026)

### 1. Ce qui est sur DEV (https://dev.leezr.com)

| Lot | SHA | Contenu |
|---|---|---|
| LC-5 | `7907db97` | `/display` installable (manifeste, service worker limité aux ressources statiques, page hors ligne) — ADR-967.13 |
| Refonte immersive | `62eca7ba` … `64365f3b` | Command Center plein écran : scènes, Tendances, célébrations, multiformat, orientation, plein écran — ADR-967.14 |
| Correctifs trouvés sur DEV | `48204f74`, `bd7a18d7` (voir § 7 pour le SHA publié) | Une vue à 10 indicateurs tient sur un écran mural, sans rien masquer : libellé, chiffre, variation, période, « Estimé », « Non mesuré » |

Entre-temps, CC1 a publié sa chaîne (`0e3149b9`, puis `3d35ad17`) ; les fenêtres ont été alternées en avance rapide.

URL utiles :
- Écran : https://dev.leezr.com/display (installable ; sur iPhone : Partager → Sur l'écran d'accueil).
- Appareils : https://dev.leezr.com/platform/live-cockpit/devices
- Profils d'affichage (aperçu en 5 formats, orientation) : https://dev.leezr.com/platform/live-cockpit/profiles

### 2. Fonctionnalités disponibles

- **Scènes plein écran** en fondu (opacité et transform seulement). À chaque entrée, les compteurs montent et se posent exactement sur la valeur de l'API, chaque devise à part.
- **Tendances** : historique réel du MRR sur 12 mois, courbe tracée progressivement, sans aucun point inventé.
  - Libellé factuel « Première valeur positive sur la période : … ».
  - Une série entièrement à zéro reste affichée (zéro ≠ indisponible).
- **Célébrations** au centre, comme dans la maquette : médaillon, confettis, « +1 CLIENT » ou montant, total réel seulement si l'écran y a droit, aucun nom.
  - Rafales regroupées (paiements sommés par devise) ; une seule scène à la fois ; la rotation attend puis reprend sur la même vue.
  - Retrait d'une permission : la scène visible concernée s'arrête aussitôt, la file et le bandeau sont purgés.
  - Animations coupées à distance : arrêt immédiat.
- **Multiformat** : mise en page par container queries. Aperçu en 5 formats dans l'éditeur de profil : TV, tablette paysage, tablette portrait, téléphone portrait, téléphone paysage.
- **Orientation** : auto, portrait ou paysage, héritée du profil et surchargeable par écran.
  - Verrouillage natif là où le navigateur l'autorise.
  - Quart de tour artificiel **seulement sur choix explicite**, désactivé par défaut.
- **Plein écran** : bouton dédié (API Fullscreen avec repli WebKit), masqué là où l'API manque. Zones sûres respectées. Couleurs PWA alignées (#060914).
- **Mouvement réduit** (`prefers-reduced-motion`) : les mêmes scènes, immobiles.

### 3. Résultats des tests (sur les SHA exacts publiés)

| Preuve | Résultat |
|---|---|
| Suite PHP (SQLite) | 6410 OK, 7 ignorés (0 échec) |
| JavaScript | 115/115 |
| Build | OK |
| Migrations depuis le dev précédent | OK, 0 en attente |
| Recette configuration distante (MySQL, Reverb réel) | 4/4 |
| Recette Command Center LC-3 (MySQL) | 8/8, 1 ignoré (coupure Reverb, nécessite un fichier PID) |
| Recette immersive (MySQL, écritures réelles) | 11/11 sur `408a4ef6`, endurance comprise ; 11/11 hors endurance sur `48204f74`, scénario 12 (nombreux indicateurs) compris |
| Endurance : 200 rotations, environ 17 min | nœuds DOM 354 → 474, écouteurs 172 → 174, mémoire 10,9 → 11,8 Mo après GC, thread principal occupé 2,6 % |
| CI GitHub dev | Build & Deploy OK ; tests CI : voir § 7 |

### 4. Captures et vidéos

- Captures (versionnées) : `docs/bmad/device-manager-live-cockpit/e2e-immersive/*.png`. Chaque scène y figure pour la TV, le desktop, la tablette paysage et portrait, et l'iPhone portrait et paysage, plus l'orientation, le mouvement réduit et les nombreux indicateurs.
- Vidéos (hors dépôt, à cause du poids), dans `/Users/djamel/Sites/leezr-live-cockpit/docs/bmad/device-manager-live-cockpit/e2e-immersive/videos/` :

| Fichier | Durée | Scène |
|---|---|---|
| 00-pairing.webm | 0:17 | appairage de l'écran de recette |
| 01-full-rotation.webm | 1:05 | rotation complète, fondus, courbe MRR réelle, compteurs |
| 02-signup-celebration-resume.webm | 0:26 | inscription réelle → « +1 CLIENT », puis reprise de la rotation |
| 03-payment-celebration-resume.webm | 0:19 | paiement test réel → montant et total encaissé |
| 04-burst.webm | 0:32 | rafale : +1 client, puis +2 clients, puis 2 paiements sommés |
| 05-permission-during-celebration.webm | 0:25 | retrait de permission pendant une célébration : arrêt immédiat, purge |
| 06-remote-change-interrupts.webm | 0:08 | animations coupées à distance pendant une célébration |
| 07-sizes.webm | 2:20 | toutes les tailles, chaque scène, plus une célébration |
| 08-orientation.webm | 0:11 | pas de quart de tour sans choix explicite, puis quart de tour choisi |
| 09-reduced-motion.webm | 0:09 | mouvement réduit |
| 10-permission-during-crossfade.webm | 0:22 | retrait de permission pendant un fondu |
| 12-many-indicators.webm | 0:14 | Finance avec 10 indicateurs : tout tient à l'écran |

- Ouvrir le dossier depuis le Mac : `open /Users/djamel/Sites/leezr-live-cockpit/docs/bmad/device-manager-live-cockpit/e2e-immersive/videos`
- Comparaison avec la maquette : `/Users/djamel/Sites/leezr-live-cockpit/docs/bmad/device-manager-live-cockpit/e2e-immersive/videos/comparaison/maquette-vs-leezr.png`, avec les captures de la maquette `mock-*.png` à côté.

### 5. Écarts avec la maquette

Remplacé par la reproduction stricte : voir la partie A et `comparaison-maquette/README.md`.

### 6. Limites
- **Données de DEV** : le MRR est nul sur 11 mois. La courbe est donc plate puis monte en décembre 2026, ce qui est conforme aux données réelles.
- **iOS** : en Safari comme en mode installé, pas d'API plein écran ni de verrouillage d'orientation. Le mode installé est déjà plein écran, mais pas toutes les zones système. Le bouton « Plein écran » est masqué sur iPhone. Le quart de tour reste à activer explicitement si on en a besoin.
- **Reverb distant (DEV)** : non déployé (reporté par décision). DEV fonctionne en actualisation périodique, signalée comme telle à l'écran (« Actualisation périodique »). Le temps réel est prouvé en local avec un Reverb réel.
- **Profil « Recette LC-4 »** : laissé en place, car l'iPhone du propriétaire y est rattaché.
- **Recette sur DEV** : faite en lecture seule (liste des appareils, profils, aperçu en 5 formats). C'est elle qui a révélé le débordement à 10 indicateurs, corrigé depuis. L'iPhone était hors ligne : à vérifier par le propriétaire à son réveil.

### 7. État final de la publication

Complété à la publication du correctif (SHA, CI) — voir la fin de ce fichier.
