# Mission 1 — LC-2 + LC-3 : temps réel et véritable Platform Command Center (mandat ChatGPT, 2026-12-12)

Résumé fidèle de la décision de ChatGPT (architecte), reçue dans la conversation dédiée. Les corrections techniques de LC-2 sont reportées dans `LC-2-conception-temps-reel.md` (encadré de révision).

## Cadre
- **Pourquoi** : le propriétaire trouve le développement trop long. LC-2 et LC-3 sont regroupés en **une seule mission de livraison**.
- **Livrable** : le **véritable Live Cockpit**, fonctionnel, animé et connecté en temps réel, fidèle à la **capture officielle du propriétaire**.
- **Roadmap** : Mission 1 (LC-2 + LC-3) → Mission 2 (DM-4, LC-4, LC-5 : configuration distante, profils, sons, rotation avancée, PWA/kiosque) → Mission 3 (LC-6 + RC-1 : qualification) → PROD (autorisation explicite du propriétaire). LC-7 (Android natif, ESP32) après la première PROD.

## LC-2 (rappel des exigences)
- Signal sans valeur, journal durable `platform_live_events`, capture transactionnelle, dispatch immédiat après commit, récupération, séquences sûres sous concurrence, curseur opaque, déduplication métier, reprise après coupure, invalidation ciblée, protection contre les courses du cache, aucune célébration rejouée.
- Distinguer les événements commerciaux des changements de valeurs agrégées.
- Canaux individuels par appareil et autorisations Platform distinctes. Le retrait de droits ne dépend jamais de la seule déconnexion du client.
- Événements : billing, abonnements, entreprises, appareils, **incidents significatifs et leurs résolutions**. Les autres indicateurs sont rafraîchis par battement, en limitant les calculs inutiles.
- Le nombre de connexions Reverb n'est **pas** une mesure de présence humaine.
- Reverb :
  - origines autorisées, WSS, limitations ;
  - supervision et redémarrage automatique ;
  - isolation des environnements.
- Aucun comportement Company modifié sans coordination avec Claude Code 1.
- Performance :
  - 500 ms dans de bonnes conditions, p95 < 1 s, mesurés de la validation métier jusqu'au rendu ;
  - p50, p95, p99, max et conditions de mesure ;
  - 200 événements réels et essais en charge sur plusieurs appareils ;
  - lectures mutualisées (le SQL ne croît pas avec le nombre d'écrans) ;
  - pas de LEEZR P500.

## LC-3 — Platform Command Center (réaliser directement le design final)
- Affichage **distinct des tableaux de bord administratifs Vuexy**.
- Interface immersive sombre et premium :
  - grands KPI lisibles à distance ;
  - compteurs animés ;
  - horloge actualisée chaque seconde.
- Indicateur **LIVE** qui reflète le transport réellement connecté.
- Vues et rotation :
  - **cinq vues par défaut**, adaptées aux indicateurs disponibles et autorisés ;
  - rotation automatique avec barre de progression.
- Animations déclenchées par les événements.
- État des systèmes et de la connexion.
- Adaptation smartphone, tablette, ordinateur et écran TV.
- Déjà acquis, à conserver :
  - anti-veille ;
  - redirection après appairage ;
  - respect des indicateurs attribués à chaque appareil.
- Interdits :
  - **aucune donnée fictive** dans l'application livrée ;
  - **aucun bouton de simulation** dans l'affichage réel ;
  - **aucune donnée nominative d'entreprise**.
- Reporté :
  - objectifs commerciaux personnalisés ;
  - personnalisation avancée, profils éditables, sons configurables, mode kiosque complet (mission suivante).
- UX : un seul espace Platform › Live Cockpit ; accès au Command Center depuis les appareils déjà appairés ; consulter Modern Web Guidance avant le frontend.

## Autonomie
- Ne plus s'interrompre pour les arbitrages techniques courants. On prend les décisions réversibles dans le périmètre, on les documente et on avance.
- ChatGPT n'est sollicité que pour :
  - un changement majeur d'architecture ;
  - un blocage réel ;
  - un risque de sécurité ;
  - une décision métier non définie.
- Deux commits locaux distincts, LC-2 et LC-3. Aucun lot intermédiaire.

## Recette finale commune
- Exigences LC-2, plus pour LC-3 :
  - écran réel connecté à Reverb ;
  - paiement réel de recette → actualisation et animation ;
  - nouvelle entreprise → animation ;
  - compteurs animés sans doublon ;
  - rotation des vues ;
  - coupure réseau et reprise, repli en polling, retour automatique au temps réel ;
  - indicateurs modifiés depuis Platform ;
  - permissions ;
  - affichage adaptatif ;
  - anti-veille.
- Captures, et vidéo si possible.
- Latence de bout en bout.
- Suites PHP, MySQL, Redis, JS et E2E ; build final ; **zéro anomalie bloquante**.

## Publication
- L'autorisation DEV de LC-1.3 reste valable selon ses conditions.
- LC-2 + LC-3 : rapport commun de clôture avant publication ; activation de Reverb sur DEV coordonnée avec Claude Code 1.
- Aucune PROD.
