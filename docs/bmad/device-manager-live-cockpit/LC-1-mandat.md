# LC-1 — Mandat validé (revue ChatGPT du cadrage, 2026-12-12)

Référence : `LC-1-cadrage.md`. Verdict : **GO LC-1 avec amendements**. Les réponses de ChatGPT sont des orientations techniques ; les décisions du propriétaire sont au §11 de l'audit DM-0.

## Décisions techniques
- **Q1 — Registre** : `CockpitMetricRegistry`, distinct de `WidgetManifest`, est validé. Le registre définit **ce qu'on mesure**, les widgets **comment on l'affiche**. Il réutilise les services canoniques et ne fait aucun calcul métier divergent.
- **Q2 — Permissions** : double filtre obligatoire, `view_live_cockpit` puis la permission source. Il s'applique aux valeurs **et au catalogue**. Un indicateur non autorisé n'est ni calculé ni exposé. Pour les appareils, les capacités doivent permettre une sélection fine des indicateurs, pas une famille entière par défaut.
- **Q3 — Total des entreprises** : **toutes** les entreprises du périmètre, avec une ventilation par statut réellement présent dans le modèle. Il faut distinguer entreprises actives, entreprises payantes, abonnements actifs et entreprises en essai. Les entreprises de test, archivées ou supprimées suivent une politique d'inclusion explicite.
- **Q4 — Encaissé** : la fenêtre de 30 jours glissants est acceptée, avec le libellé « 30 derniers jours », jamais « ce mois ». Il faut préparer les périodes calendaires (aujourd'hui, hier, cette semaine, ce mois, cette année) avec un fuseau horaire de reporting explicite.
- **Q5 — Interface** : la section **Platform › Live Cockpit › Indicateurs** est définitive, pas une page de recette.
  - Contenu : compteurs par qualité, liste des indicateurs autorisés, recherche, filtres famille et qualité, valeur et unité, définition et période, source et fraîcheur, motif.
  - États vides et erreurs traités.
  - Aucune section future affichée, aucun onglet vide.
  - Conventions Vuexy, et Modern Web Guidance consulté avant le frontend.

## Qualité des mesures
- La qualité a trois valeurs : `canonical`, `estimated` (approximation légitime et documentée), `unavailable`.
- La **fraîcheur est indépendante de la qualité** : une mesure exacte peut devenir `stale`.
- **Un bug de calcul n'est pas une estimation.** Ces indicateurs sont `unavailable` jusqu'à leur correction canonique :
  - le churn qui compte les remplacements d'abonnement ;
  - les essais en cours qui incluent des essais échus ;
  - la conversion d'essai, sauf si le proxy est validé ;
  - toute somme entre devises.
- Une mesure partielle est nommée comme telle, sinon elle est `unavailable`. Exemple : files d'attente hors Billing.
- Sessions HTTP récentes : `canonical` pour cette définition précise. Ce n'est **jamais** une présence humaine.
- Aucun zéro fictif.

## Billing
- Claude Code 1 corrige les 9 écarts transmis. Le cockpit intègre les sources corrigées après coordination, sur annonce de chaque commit.
- Aucun calcul financier concurrent dans le Live Cockpit.
- Aucune agrégation de devises sans politique de conversion validée.

## Cache et performance
- Invalidation par indicateur, prête pour les événements de LC-2.
- Protection contre les recalculs concurrents.
- Permissions vérifiées avant toute lecture du cache.
- `as_of` donne l'instant réel du calcul.
- Distinguer trois cas : erreur de calcul, donnée indisponible, valeur périmée.
- Limiter le nombre d'indicateurs par appel.
- Un TTL de plusieurs minutes ne doit jamais bloquer une actualisation après un événement métier.
- Objectif : 500 ms en conditions favorables, p95 inférieur à 1 s. Le chantier transversal P500 n'est pas lancé.

## Direction artistique
- Administration en Vuexy. Le Command Center immersif (LC-3 et LC-4) est distinct ; il a pour référence la capture fournie par le propriétaire.
- LC-1 prépare les mesures de ses vues (globale, financière, commerciale, utilisateurs, infrastructure) sans implémenter l'immersif.

## Recette et livrables
- **Tests** : suite complète après le rebase, avec justification des 13 tests ignorés ; tests par indicateur ; MySQL ; rapprochement avec les sources métier ; RBAC avec un opérateur non super_admin ; devises et périodes ; cache et fraîcheur ; coût SQL mesuré.
- **Build et navigateur** : build frontend, recette navigateur de la section, captures réelles. Zéro anomalie bloquante.
- **Livrables** : commit local, ADR, catalogue des mesures, matrice de permissions, état des corrections Billing, résultats des tests, captures.
