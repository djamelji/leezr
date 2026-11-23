# Workforce 6.0 · 32 — Lot 3 : refonte du planning Company (diagnostic, conception, réalisation, recette)

> 2026-11-23 · ADR-893 · local, non poussé, non déployé. Base : lot 2 (`c638ec0e`). Recette sur `leezr.test` (consultation)
> et sur le clone `leezr_recipe_lot0` (toutes les écritures), navigateur réglé sur **Europe/Paris**.

## 1. Diagnostic initial (planning et dépendances directes)

| Sujet | Constat avant le lot |
|---|---|
| **Fuseaux (critique)** | La semaine était calculée avec `toISOString()` sur un minuit local : pour un navigateur à Paris, la grille affichait **21 → 27** sous un titre « 22 – 28 nov. » et **aucun créneau** (0 au lieu de 11). Invisible jusqu'ici parce que la machine de recette et les E2E tournent en UTC (mesuré : UTC 11 créneaux, Paris 0, New York 11). |
| Fuseaux (serveur) | Créneaux stockés en heure murale + colonne `timezone`, pointages en instants UTC — mais comparés tels quels : échange de créneau (« déjà commencé »), clôture de créneau, retards / départs anticipés des feuilles de temps, fenêtre de nuit (21 h UTC = 22 h Paris), découpage des journées à minuit UTC, date d'un pointage = jour UTC. |
| Fuseaux (salarié) | « Mon espace », l'accueil personnel, la fiche (planning du jour) convertissaient l'heure murale par le navigateur : **+1 h** affichée en France. |
| Nuit | Impossible de créer un créneau 22:00 → 06:00 depuis le formulaire : la fin était envoyée le même jour (422, message anglais brut). Déplacer un créneau de nuit le ramenait sur une seule journée. |
| Zone d'un créneau | Formulaire = zone du **navigateur** ; modèle et déplacement = `'Europe/Paris'` codé en dur (un `if('FR')` déguisé). |
| Concurrence | Le formulaire de modification n'envoyait pas `expected_updated_at` : deux responsables s'écrasaient **en silence** (seuls les déplacements étaient protégés, ADR-869). |
| Périmètre | La grille semaine renvoyait **toute l'entreprise** alors que l'agenda et les disponibilités appliquent le périmètre de planification (`PlanningScope`) : un responsable voyait 11 personnes en semaine et 3 dans l'agenda. |
| Lecture seule | Un clic sur une cellule vide ouvrait la création pour un lecteur ; les personnes dont le contrat n'est pas transmis apparaissaient « Sans contrat actif ». |
| Semaine | 7 jours qui ne tenaient pas à 1440 px (samedi hors champ), trois niveaux de navigation concurrents (Semaine/Jour/Postes/Mois + « Par salariés / Par postes »), absences en petites puces, pas de total par personne ni de total du jour lisible, couverture seulement en lignes repliables. |
| Postes | Besoins et personnes disponibles affichés, mais les personnes n'étaient pas cliquables et « Affecter » ouvrait un formulaire vide. |
| Jour | Agenda horaire FullCalendar à une colonne : une personne par bloc géant, illisible pour une équipe. |
| Mobile | Liste du jour correcte ; pas de saut direct vers un jour, pas de filtre, conflit congé + créneau non signalé sur le créneau. |
| Architecture | `planning/index.vue` = 6 886 lignes (état, grille, barres, mobile, tous les tiroirs). |

## 2. Convention horaire (ADR-893) — `App\Core\Workforce\ShiftTime`

- **Créneau = heure murale** du lieu de travail (`start_at` / `end_at` + `timezone`), affichée telle quelle, jamais convertie par le navigateur.
- **Pointage = instant UTC** ; tout horodatage système aussi.
- Toute comparaison créneau ↔ maintenant / pointage passe par `ShiftTime::startInstant / endInstant / hasStarted / hasEnded` ; une **durée** est le temps réellement écoulé (une nuit de changement d'heure dure 7 h ou 9 h).
- Une journée de pointage est le **jour local** de la société (`ShiftTime::companyZone` = zone du marché) ; le découpage à minuit et la fenêtre de nuit se font en heure locale.
- Une heure locale inexistante (02:30 au passage à l'heure d'été) est résolue à l'instant valide suivant.
- **Zone d'un nouveau créneau** = zone de son lieu de travail, sinon zone du marché de la société (`worldStore`, ADR-435). Jamais le navigateur, jamais un pays codé en dur.
- **Fin ≤ début = lendemain** (`wallSpan`) : formulaire, application d'un modèle, déplacement.
- Front : `localIsoDate()` (jour local) remplace `toISOString().slice(0, 10)` ; `timeOfDay()` / `wallDate()` lisent l'heure murale.
- **Historique non modifié** : 2 des 69 pointages de la société 1 portent la date UTC au lieu du jour local (pointages entre 00:00 et 01:00/02:00) ; aucune feuille de temps déjà générée n'est recalculée. Une régularisation éventuelle demande une décision distincte.

## 3. Conception (wireframes)

### Semaine (vue principale)

```
‹ 22 – 28 nov. 2026 ›  [Aujourd'hui]                          ≡ Regrouper : Équipe ▾   ↶ ↷  ⋯
┌ Collaborateurs 52 · 14 sans contrat │ Planifiés 10 · 59 h 30 │ Sans créneau 28 │ Absents 1 │ Alertes 1 · 41 à couvrir ┐ ← filtrent les lignes
[🔍 Rechercher]  [Tous | Planifiés]  [Filtres]
▌ 2 créneaux en brouillon, non visibles des salariés          ☐ Tout sélectionner   [Publier la semaine]
› Modèles (palette : glisser ou « armer » un modèle)
┌──────────────────┬───────┬───────┬─────────┬───────┬───────┬───────┬───────┬─────────┐
│ 52 COLLABORATEURS│ Dim 22│ Lun ㉓│ Mar 24  │  …    │       │       │ Sam 28│  TOTAL  │
│                  │1h·2 p.│66h·10p│ —·0 p.  │       │       │       │       │         │
│                  │ ▬▬ 11/62 (couverture du jour)                                    │
├ DIRECTION · 2 · 22 h 30 ──────────────────────────────────────────────────────────────┤
│ BD Bob Dupont    │▌06:15–│▌14:00–│         │       │▌22:00–│▌22:00–│       │ 22 h    │
│    Direction     │ 30 min│ 7 h   │         │       │ 7 h 30│ 7 h ☾ │       │ 4 j·/35h│
│ TB Thomas B.     │       │[Congés payés]⚠ créneau encadré rouge = conflit │ ▬▬▬     │
│ SA Sal Arie      │ ░░░░ sans contrat actif : ligne atténuée, pas de création ░░░░ │  —     │
├──────────────────┴───────┴─── Total du jour (pied collant) ───────────────┴─────────┤
```
- clic sur une cellule vide → modèle rapide / formulaire ; clic sur un bloc → détail ; ⋮ → modifier, dupliquer, copier, publier, supprimer, remplacement ; glisser un brouillon ; Ctrl/Maj pour sélectionner des cellules (application groupée) ; coller.
- couleur = information : couleur métier du modèle, sinon état (publié plein, brouillon pointillé) ; bleu = absence ; rouge = conflit ; lune = nuit.

### Postes
Besoins du jour par créneau (affecté / requis, déficit) → déplier → **personnes disponibles cliquables** → formulaire pré-rempli (personne, horaires du besoin) → règles serveur (sureffectif = confirmation détaillée) → créé.

### Jour (nouveau par défaut : frise de l'équipe)
```
9 pers. · 58 h 30 · Couverture : 6 affectés sur 62 requis              [◯ Afficher toute l'équipe]   [Frise | Agenda]
              05h  06h  07h  …  12h  13h  14h  …  19h  20h  21h  22h  23h  24h
E2E L.235118      ▐06:00–14:00 · 8 h ▌                  │ (ligne rouge = maintenant)
Thomas B. ░ Congés payés ░░░░░░░░░░░▐13:00–19:00▌(encadré rouge : en congé ce jour)
Bob Dupont                            ▐14:00–21:00 · 7 h ▌
```
clic sur la frise vide → créer à cette heure ; « Agenda » = l'ancien agenda horaire (glisser-déposer FullCalendar conservé).

### Mois
Inchangé (synthèse par jour : publiés, brouillons, absences, alertes, déficit) ; mêmes filtres partagés.

### Téléphone
```
‹  Lundi 23 novembre  ›
   9 pers. · 58 h 30 · 6/62
 D   L   M   M   J   V   S        ← un tap = un jour (point vert/rouge = planifié / déficit)
22 ㉓  24  25  26  27  28
[Nouveau créneau] [⌕ filtres] ↶ ↷
⚠ 20 besoins non couverts ce jour ▾
Thomas B. ▐⚠ En congé ce jour (absence validée) 13:00–19:00 · Publié ▌ [⋮ actions tactiles]
```
Alternatives tactiles explicites : « Déplacer vers… » au lieu du glisser, coller sur un salarié choisi, menu d'actions ≥ 40 px.

## 4. Réalisation — composants

| Fichier | Rôle |
|---|---|
| `planning/planningContext.js` | contexte unique fourni par la page (état, store, actions) — remplace 50 props |
| `planning/useWeekBoard.js` | données dérivées pures : jours (totaux, couverture), état d'une personne, chiffres de la semaine |
| `planning/_WeekToolbar.vue` | période, regroupement, annuler/rétablir, chiffres filtrants (AppStatStrip), recherche, filtres, publication |
| `planning/_WeekPalette.vue` | palette de modèles + barre de sélection multiple |
| `planning/_WeekGrid.vue` | grille semaine (colonnes fixes, totaux, couverture du jour, absences, conflits, pied collant) |
| `planning/_DayTimeline.vue` | frise du jour personnes × heures |
| `planning/_MobileDay.vue` | journée téléphone (bande 7 jours, filtres, conflits) |
| `planning/_PostsView.vue` | affectation directe d'une personne disponible ; carte de besoin = bouton accessible |
| `planning/index.vue` | 6 886 → ~5 950 lignes : état, écritures, tiroirs et dialogues (inchangés) |
| `modules/.../planningVisuals.js` | `wallSpan`, `wallDate` |
| `utils/datetime.js` | `localIsoDate` (8 écrans corrigés) |
| `app/Core/Workforce/ShiftTime.php` | convention horaire |
| `ShiftReadModel::forWeek` + `ShiftQueryController::week` | périmètre de planification |
| `ShiftSwapService`, `ShiftSwapController`, `CompleteShiftUseCase`, `GenerateTimesheetUseCase`, `AccountingDayAllocator`, `ClockInUseCase`, `Shift::plannedDurationMinutes` | comparaisons en instants, jour local, durée réelle |

Aucune migration, aucune table, aucun nouveau composant statistique (AppStatStrip réutilisé), couleurs du thème uniquement (les couleurs métier des modèles restent celles choisies par la société).

## 5. Recette

### Fonctionnelle (clone, navigateur Europe/Paris, vrais services)

| # | Parcours | Résultat |
|---|---|---|
| 1 | Collaborateurs | « Tous » = **52** lignes (leezr.test et clone) ; chiffres : 14 sans contrat, 36 sans créneau (leezr.test) |
| 2 | Semaines | 22 – 28 nov. → 29 nov. – 5 déc. → retour ; colonnes = jours locaux (Paris = UTC = New York) |
| 3 | Création | cellule vide → modèle rapide → avancé → 22:00 / 06:00 → **201**, bloc « 22:00–06:00 ☾ » |
| 4 | Modification | fin 05:00 → bloc « 22:00–05:00 » |
| 5 | Déplacement | glisser du vendredi au samedi → déplacé, toujours de nuit |
| 6 | Duplication | copier le créneau → coller sur le vendredi → créé (copie de semaine / duplication via menu non rejouées) |
| 7 | Annuler / rétablir | collage annulé (0) puis rétabli (1) |
| 8 | Règles | sureffectif : refus + dialogue « Dépassement du besoin » détaillé, confirmation → 201 |
| 9 | Absences | bandeau dans la cellule ; créneau sur congé validé encadré rouge (semaine, jour, téléphone) |
| 10 | Couverture | jauge par jour (affectés / requis), lignes par catégorie ; « 41 à couvrir » identique dans les chiffres et le bandeau |
| 11 | Affectation par poste | personne disponible cliquée → formulaire pré-rempli → confirmation sureffectif → **201** |
| 12 | Publication | « Publier la semaine » : brouillons 3 → 0, bandeau disparu |
| 13 | Conflit simultané | 2ᵉ session enregistre d'abord → la 1ʳᵉ reçoit **409** + dialogue « leur version / la vôtre » (avant : écrasement silencieux) |
| 14 | Côté salarié | Bob voit « 22:00 – 05:30 » dans son espace, navigateur Paris |
| 15 | Droits | lecteur (`planning_view`) : son périmètre (3 personnes), aucune création, API 403 ; compte sans accès planning : page 403 |
| 16 | Isolation | `shifts/week` avec la société 2 → 403 |
| 17 | Minuit | fin au lendemain dans la requête, lune, frise jusqu'à 24 h |
| 18 | Heure d'été / hiver | tests serveur : nuit du 29/03 = 7 h, du 25/10 = 9 h, découpage à minuit local, Paris / New York / UTC |
| 19 | Téléphone | bande 7 jours, jour courant sélectionné, filtres, conflit signalé |
| 20 | Thèmes | captures claires et sombres, 0 erreur console |

Performance : semaine de 52 personnes affichée en ~1,2 s (clone, serveur PHP local).

### Tests
- PHP : `Adr893ShiftTimeTest` (marchés, nuit, heure d'été/hiver, jour local), `WorkforcePlanningBoardTest::test_week_scope_matches_the_board_perimeter` ; deux jeux de données corrigés (pointages = instants UTC) ; `WorkforceCockpitB2Test` : profil RH pour la semaine. Suite complète : voir l'ADR.
- E2E (clone) : nouveau `workforce-lot3-planning.spec.js` en Europe/Paris (3/3) ; `grid-refonte`, `m6b-grid`, `m6d-views`, `m6e-a11y`, `m6e-loadperf`, `wg4a`, `phaseA`, `sp1a` verts ; specs de l'agenda épinglées sur « Agenda » ; `ux4 › profils` corrigé (le sélecteur comptait l'en-tête comme un onglet, défaut antérieur) ; **reste rouge** : `ux4 › créneau créé` — sur ce clone, le serveur demande une confirmation de sureffectif (données de couverture du clone), le spec ne la gère pas.

### Captures
`captures/lot3/before/` (avant, navigateur UTC) et `captures/lot3/after/` : semaine, postes, jour, mois, téléphone, tablette, clair/sombre, 52 collaborateurs (`planning-week-52-tall`), créneaux + absences + alertes (`clone-week-*`), création de nuit, conflit simultané, affectation par poste, sureffectif, lecteur, espace salarié.

## 6. Limites et suites

1. Les durées affichées côté navigateur restent la différence d'heures murales : une nuit de changement d'heure montre 8 h là où le serveur compte 7 h ou 9 h (les calculs serveur, feuilles de temps et paie sont justes).
2. Les tiroirs et dialogues restent dans `index.vue` (~5 950 lignes) ; les sous-composants réutilisent `_planning.scss` en style « scoped » (CSS compilé dupliqué par composant) — à scinder par composant au lot suivant.
3. Mois : non refondu (synthèse existante conservée).
4. 2 pointages historiques datés du jour UTC (société 1) : non régularisés sans décision.
5. Le temps réel reste en polling sur `leezr.test` (le planning se rafraîchit par le bus d'événements existant, identique avec Reverb).
6. Le spec `ux4 › créneau créé` dépend de la couverture du clone.
