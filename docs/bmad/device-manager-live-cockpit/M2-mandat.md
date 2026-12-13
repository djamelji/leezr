# Mission 2 — DM-4 + LC-4 + LC-5 : mandat (ChatGPT, 2026-12-13)

> GO développement immédiat. Reverb DEV en attente d'infrastructure (option C). NO-GO PROD.
> Une seule mission, trois commits distincts, avec leurs ADR. Pas de validation intermédiaire pour les décisions
> techniques courantes. Une seule livraison DEV, après qualification commune et autorisation de publication.

## Arbitrages

| Question | Décision |
|---|---|
| Q1 Organisation | Une mission unique, trois commits distincts |
| Q2 Profils | Profils partagés, avec personnalisation par appareil |
| Q3 Sons | Oui, désactivés par défaut, volume configurable |
| Q4 Mode nuit | Oui, configurable, sans relâchement automatique imposé de l'anti-veille |
| Q5 Objectifs commerciaux | Reportés : **ne pas créer `platform_cockpit_goals`** |
| Q6 Service worker | Oui, limité à `/display`, sans persistance de données métier sensibles |

## DM-4 — Configuration distante complète

But : ne plus jamais toucher physiquement un appareil après son installation.
- Contrat générique de configuration par application ; versionnement.
- ETag / If-None-Match, **avec vérification préalable des droits actuels** : une configuration inchangée ne veut pas
  dire que les droits sont toujours valides.
- Historique des modifications ; restauration d'une configuration précédente, sous les droits **actuels**. Une
  restauration ne rétablit jamais des capacités révoquées.
- Configuration désirée et configuration effectivement appliquée ; propagation automatique ; reprise après coupure.
- Audit. Aucun réappairage ni rechargement pour une modification ordinaire.

## LC-4 — Profils d'affichage

- Profils partagés dans le module Live Cockpit existant. Un appareil utilise un profil ou une configuration propre.
  Un profil peut être affecté à plusieurs appareils.
- Surcharges explicites par appareil, avec retour aux valeurs héritées du profil.
- Contenu d'un profil : nom, sélection et ordre des vues, sélection et disposition des indicateurs, durée de rotation,
  rotation activable, animations événementielles, sons de célébration, volume, mode nuit, anti-veille, aperçu réel,
  affectation à plusieurs appareils.
- Une modification de profil se propage automatiquement à tous ses appareils, en conservant leurs surcharges.
- Les capacités restent une barrière de sécurité indépendante : un profil n'étend jamais implicitement les droits.
  2FA pour une extension de capacités ou une opération sensible, jamais pour la présentation.
- **Sons** : désactivés par défaut ; seulement pour les célébrations autorisées ; volume avec surcharge par appareil ;
  respect de l'autoplay : un geste d'activation quand le navigateur l'exige, sans prétendre que le son est actif tant
  qu'il ne l'est pas ; jamais rejoués lors d'une resynchronisation.
- **Mode nuit** : plage horaire avec fuseau explicite ; écran assombri ; animations et sons désactivables. Ne pas
  prétendre piloter la luminosité matérielle. L'anti-veille reste un réglage indépendant, jamais coupée la nuit sans
  choix explicite.

## LC-5 — PWA et kiosque

- Manifeste dédié aux écrans ; installation sur les appareils compatibles ; plein écran selon les capacités réelles.
- Reprise automatique de l'application attribuée après redémarrage.
- Service worker limité au périmètre Display, sans intercepter les autres interfaces Leezr :
  - ressources statiques uniquement ;
  - aucune donnée financière, réponse d'API authentifiée, identité secrète ou jeton.
- Les dernières valeurs autorisées peuvent rester **en mémoire** pendant une coupure, avec leur fraîcheur. Après un
  redémarrage hors ligne sans donnée autorisée : état indisponible.
- Mise à jour propre du shell à chaque déploiement. Le mode kiosque navigateur n'est pas un verrouillage matériel.
- Tester Safari iPhone et Android quand les appareils sont disponibles. Consulter Modern Web Guidance.

## UX

- Une seule entrée Platform › Live Cockpit : Vue d'ensemble, Appareils, Profils d'affichage, Indicateurs, Événements
  (si réellement fonctionnels). Un bouton Paramètres seulement pour de vrais réglages communs.
- URL propres ; réglages non dispersés ; conventions Vuexy, VCard cohérentes, responsive.
- Le Command Center garde la référence graphique officielle.

## Reverb

Polling opérationnel sur DEV ; Reverb reste le transport cible ; les recettes Reverb locales et les objectifs de
performance sont maintenus. Aucune intervention serveur à privilèges sans autorisation.

## Recette finale commune

Profils (création, modification, affectation multiple, propagation, surcharges), retrait de permissions, absence de
2FA injustifiée, historique et restauration sécurisée, configuration hors ligne puis application à la reconnexion,
rotation et réorganisation des vues, sons et autoplay, mode nuit, installation PWA, mise à jour du service worker,
anti-veille, redémarrage et reprise, absence de fuite en cache, Reverb et polling, régressions, suites SQLite, MySQL,
JS, E2E et build. Captures desktop et mobile, commits, ADR, preuves.

## Gouvernance

Enchaîner DM-4, LC-4 et LC-5 sans attente ; un point à chaque jalon sans interrompre le développement ; coordonner
les fichiers partagés avec Claude Code 1 ; aucun nouveau lot intermédiaire ; ne pas lancer LEEZR P500 ; aucune PROD.
