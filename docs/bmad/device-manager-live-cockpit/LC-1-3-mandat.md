# LC-1.3 — Mandat (GO de ChatGPT, 2026-12-12)

> Source : réponse de ChatGPT (architecte) au rapport LC-1.2 + proposition `LC-1-3-UX-espace-unique-proposition.md`. LC-1.2 (ADR-967.8, `f96dec4d`) validé sur rapport ; la validation matérielle de l'anti-veille sur iPhone reste à confirmer par le propriétaire. **GO LC-1.3 avant LC-2**, avec amendements.

## Décisions
- **Q1** — Vue d'ensemble dès maintenant : oui. Ce doit être le véritable point d'entrée pour administrer les écrans, pas seulement quatre compteurs : compteurs autorisés, appareils, état de connexion, alertes de disponibilité, raccourcis fonctionnels.
- **Q2** — Une seule entrée Platform › Live Cockpit : confirmé. Pour l'instant, tous les appareils Platform s'administrent depuis cet espace ; les usages Company auront leur propre interface. Ne pas anticiper une complexité de navigation pour des applications qui n'existent pas encore.
- **Q3** — GO pour la proposition UX, avec les amendements ci-dessous.

## Navigation
- Une seule entrée Live Cockpit dans le groupe Cockpit, avec les sections Vue d'ensemble, Appareils et Indicateurs.
- Profils d'affichage, Événements et bouton Paramètres : ajoutés seulement quand ils seront fonctionnels.
- L'entrée Appareils du groupe Système est supprimée dès que l'espace unifié est disponible.
- Les anciennes URL restent valides, avec une redirection compatible qui conserve les paramètres de requête. Vérifier les anciens QR codes et générer les nouveaux avec la route canonique.
- Ne dupliquer ni pages ni composants. Les deux modules techniques restent indépendants.
- **Live Cockpit désactivé alors que Device Manager reste actif** : aucun appareil ne doit devenir impossible à administrer.

## Permissions
- L'entrée de navigation est visible si au moins une section est autorisée.
- Chaque onglet, compteur, action, aperçu et donnée reste soumis à ses permissions propres.
- `view_live_cockpit` OU `view_devices` sur la vue d'ensemble n'est **pas** une autorisation générale de consulter toutes les données. Un opérateur qui n'a que `view_live_cockpit` ne voit pas automatiquement le parc ; un gestionnaire d'appareils ne voit pas automatiquement les indicateurs financiers.
- Tester des utilisateurs aux droits partiels.

## Fiche appareil
Elle réunit dans une interface cohérente :
- identité ;
- application attribuée ;
- présence et connexion ;
- télémétrie ;
- contenu affiché et sa modification ;
- aperçu ;
- état réel de l'anti-veille ;
- historique et audit ;
- actions administratives autorisées.

Conventions Vuexy, sans accumulation de réglages dispersés.

## Aperçu et configuration distante
- L'aperçu réutilise le **véritable composant de rendu** de l'appareil. Il applique les permissions sources de l'opérateur et la configuration attribuée à l'appareil.
- Il n'est **jamais** présenté comme une retransmission en direct de l'écran distant.
- Distinguer la configuration désirée (ce que l'appareil doit afficher), la dernière configuration confirmée par l'appareil, et l'état réel (connexion, anti-veille, dernière communication).
- Une modification faite pendant que l'appareil est hors ligne est indiquée **en attente d'application**.
- Réutiliser le versionnement existant si possible, sans développer tout DM-4.
- **Un appareil `display_shell` déjà appairé doit pouvoir passer en `live_cockpit` sans réappairage.** Le changement est sécurisé et audité. Si ce n'est pas possible aujourd'hui, présenter une solution sécurisée avant d'élargir le périmètre. Objectif : ne pas intervenir physiquement sur un écran déjà installé.

## Recette
- Une seule entrée de navigation ; onglets et données filtrés selon les droits.
- Anciennes URL compatibles ; QR code canonique fonctionnel.
- Appairage complet et redirection automatique.
- Modification du contenu sans réappairage ; aperçu conforme au contenu attribué.
- Modification faite pendant que l'appareil est hors ligne, puis application de la configuration après reconnexion.
- Désactivation indépendante des modules.
- Régression DM-3 et LC-1.2.
- Build frontend, suites PHP et JavaScript complètes.
- Captures réelles, desktop et mobile.
- Modern Web Guidance consulté avant le développement frontend.

## Gouvernance
- La référence artistique du Platform Command Center reste inchangée.
- Aucun contrôle fictif (rotation, profils, sons, animations). Aucun nouveau module. Ne pas démarrer LEEZR P500.
- Livrer : commit local, ADR, captures et rapport de recette.
- **Demander l'autorisation du propriétaire avant toute publication DEV de LC-1.3.** Reprendre LC-2 après validation de LC-1.3. Aucun déploiement PROD.
