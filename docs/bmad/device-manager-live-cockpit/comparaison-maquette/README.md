# Mission 2 — Comparaison stricte avec la maquette du propriétaire

Référence : `../reference-maquette/maquette.html` (code source exact de la maquette, avec les styles par défaut du bac à sable ChatGPT dans lequel le propriétaire l'a vue).
Recette : `tests/e2e/m2-reference-compare.spec.js`.

**Valeurs.** Ce sont celles de la maquette (8 750 €, 128, 2 486, 186, 12 480 €, +49 €, « Nova Services · Plan Business »). Ce sont des **fixtures isolées** : seules les réponses `metrics` / `events` de l'écran appairé sont interceptées, et seulement dans le navigateur de test. Rien n'est écrit en base, rien n'est servi par l'application, rien n'entre dans le build. Les célébrations sont déclenchées par un vrai signal Reverb qui ne porte que des clés, aucune valeur.

**Formats.** Quatre formats :
- `reference-768` : chaque scène à la taille exacte de la maquette pour cette scène (768 × sa hauteur) ;
- `tv-1920` : 1920 × 1080 ;
- `iphone-portrait` : 390 × 844 ;
- `tablette-portrait` : 820 × 1180.

**Fichiers produits pour chaque scène.**
- `NN-maquette.png` et `NN-leezr.png`
- `NN-cote-a-cote.png`
- `NN-superposition.png` (Leezr à 50 % sur la maquette)
- `NN-difference.png` (en rouge : les pixels qui diffèrent)
- `mesures.json` : part des pixels différents, seuil 48 sur la somme RVB.

Vidéos (une par format) :

```
open docs/bmad/device-manager-live-cockpit/comparaison-maquette/videos/reference-768.webm
open docs/bmad/device-manager-live-cockpit/comparaison-maquette/videos/tv-1920.webm
open docs/bmad/device-manager-live-cockpit/comparaison-maquette/videos/iphone-portrait.webm
open docs/bmad/device-manager-live-cockpit/comparaison-maquette/videos/tablette-portrait.webm
```

## Mesures au format de référence (768)

Part des pixels différents (dernière exécution) : vue d'ensemble 10,8 %, graphique 8 %, activité 11,6 %, client 7,2 %, paiement 6 %.

Analyse de l'activité (22,5 % avant correction) :
- **Écart de composition, corrigé.** Les barres remplissaient la hauteur ; elles gardent maintenant les 95 px de la maquette.
- **Écarts de données, restants.** 24 barres horaires réelles, contre 20 barres décoratives, avec leurs hauteurs ; l'axe réel (heure de début et heure de fin) ; « · CONNEXIONS / HEURE » ; « sessions récemment actives · 5 min ».
- **Autres différences.** Rangée de boutons, horloge, phase de la barre de progression.
- **Aligné.** La typographie, les tailles et le positionnement du titre, du chiffre et du libellé : seul le contour anticrénelé des glyphes ressort dans la différence.

Voir `mesures.json` (dernière exécution). Aux formats TV et portrait, la maquette n'est pas mise à l'échelle (ses tailles plafonnent à 40 et 80 px) : la différence y mesure l'adaptation, pas un écart de reproduction.

## Écarts restants : nécessaires ou injustifiés

Aucun écart n'est accepté d'office : la validation esthétique appartient au propriétaire.

| # | Écart | Nature | Justification |
|---|---|---|---|
| 1 | Boutons « + Client », « + Paiement » absents | Nécessaire | Simulation de la maquette : interdite (aucune donnée fictive en DEV/PROD). Les autres boutons de la même rangée sont les vraies vues (Vue d'ensemble, Tendances…), Pause / Reprendre, Plein écran. |
| 2 | « Wi-Fi ▰ 100 % » remplacé par le mode de transport réel (« Temps réel (WebSocket) » / « Actualisation toutes les 15 secondes ») | Nécessaire | Le navigateur ne donne pas la qualité Wi-Fi ; afficher 100 % serait inventé. |
| 3 | Libellés des tuiles : « REVENU MENSUEL RÉCURRENT (MRR) », « COMPTES UTILISATEURS ENTREPRISES » | Nécessaire | Ce sont les libellés des définitions canoniques du registre (LC-1), identiques à Platform › Indicateurs. |
| 4 | 4ᵉ tuile de la vue d'ensemble : « ENCAISSÉ CE MOIS » au lieu de « CONNECTÉS EN DIRECT » | Nécessaire | Arbitrage LC-2/LC-3 : une session HTTP ou un WebSocket n'est pas une personne. Les sessions récentes figurent dans la scène Activité sous leur libellé exact. |
| 5 | Notes sous les chiffres : « ↗ 12,8 % vs mois précédent », période réelle, ou rien | Nécessaire | La maquette écrit « ↗ Croissance » ou « Tous espaces » sans mesure. Ici, une flèche n'apparaît que si elle est calculée sur une série réelle (MRR) ; sinon on affiche la période du chiffre (« Depuis le 1er du mois »), ou rien pour une valeur instantanée. |
| 6 | Courbe 02 : croissance régulière (total cumulé), sans les creux de la maquette | Nécessaire | La courbe trace le cumul réel des encaissements sur 30 jours, qui ne baisse jamais. Les creux de la maquette sont décoratifs. |
| 7 | Axe 02 : « J-29 · J-19 · J-10 · AUJOURD'HUI » au lieu de « J-30 · J-20 · J-10 » | Nécessaire | Trente points quotidiens réels : le premier jour est J-29. |
| 8 | Titre 02 : « REVENUS ENCAISSÉS · 30 JOURS » | Nécessaire | Arbitrage D2 : les encaissements ne sont pas le MRR, le libellé doit le dire. |
| 9 | Scène 03 : 24 barres (une par heure), libellé « · CONNEXIONS / HEURE », ligne verte « N sessions récemment actives · 5 min » au lieu de « N en ligne » | Nécessaire | Arbitrage D2 : chaque barre est une heure de connexions réussies, pas un nombre de personnes. Une session récente n'est pas une présence humaine certaine. |
| 10 | Scène 03 en portrait seulement : les barres prennent la hauteur disponible | Adaptation | La maquette n'a pas de portrait. En paysage, les barres gardent la hauteur de la maquette (95) et l'espace vide en dessous, comme dessiné. |
| 11 | Scène 05 : petite ligne « Total encaissé ce mois : … » au lieu de « Nouveau MRR : … » | Nécessaire | Arbitrage : on n'écrit « Nouveau MRR » que si une hausse effective et attribuable est démontrée. On affiche donc l'encaissé réel autorisé. |
| 12 | Nom et plan sous « +1 CLIENT » et sous le paiement : absents par défaut | Nécessaire | Capacités distinctes, désactivées par défaut. Avec elles, la ligne est celle de la maquette (« Nova Services · Plan Business », « Abonnement Business · Mensuel »). |
| 13 | Tuiles légèrement plus hautes (≈ 120 px au lieu de 112) | Adaptation | La grille 2 × 2 remplit la scène, comme la maquette remplit ses 275 px. Les 17 px restants se répartissent dans les tuiles. |
| 14 | Portrait : les tuiles en une colonne, contenu centré | Adaptation | La maquette n'a pas de version portrait. Celle-ci garde les mêmes valeurs (base 360 px) et ne compresse rien. |
| 15 | Cadre gris arrondi (6 px) conservé aussi en plein écran | Fidélité | Il fait partie de la maquette ; c'est au propriétaire de décider s'il le garde sur un écran mural. |

Les éléments sans équivalent visuel dans la maquette ne sont **pas affichés** : bandeau des faits, latence, état du verrou d'écran, état du son. Ils restent pour les technologies d'assistance et les contrôles. Les boutons qu'une action exige apparaissent dans la rangée de boutons, au style de la maquette, seulement quand il le faut : « Activer le son », « Réessayer » (verrou d'écran).
