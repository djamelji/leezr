# Workforce 6.0 · 33 — Lot 3.1 : finalisation du planning (durées, E2E, structure, Mois, historique)

> 2026-11-23 · ADR-893.1 · local, non poussé, non déployé. Base : lot 3 (`302a45bb`). Écritures sur le clone
> `leezr_recipe_lot0` uniquement ; `leezr.test` en consultation. Navigateurs de recette en Europe/Paris (et UTC / New York
> pour les durées).

## 1. Audit ciblé des écarts (causes)

| Écart | Cause trouvée |
|---|---|
| Durées fausses les nuits de changement d'heure | Le navigateur faisait `fin − début` sur les heures murales (8 h pour 22:00–06:00 toujours). Côté serveur, trois autres sites faisaient pareil : le validateur des règles (durée travaillée, repos quotidien) et l'export « planning » (durée). |
| **Export « planning » décalé d'une heure** (trouvé en auditant) | Les heures de début / fin des créneaux étaient converties comme des instants UTC (`setTimezone`) → +1 h / +2 h en France. Le test existant masquait le défaut : son jeu de données écrivait les créneaux en UTC, contrairement à l'application. |
| `ux4 › créneau créé` rouge | Sur le clone, la journée a déjà la couverture requise : le serveur refuse **sans écrire** et demande une confirmation de sureffectif (ADR-719/831). Le scénario ne connaissait pas cette interaction ; la modification qui suit (allongement à 12:30) déclenche la même règle. |
| `index.vue` ~5 950 lignes | Tous les tiroirs, dialogues, sélecteurs et la vue Jour restaient dans le gabarit de la page. |
| CSS dupliqué | `_planning.scss` importé en `scoped` par 5 composants → compilé 5 fois ; les composants nouvellement extraits n'avaient plus aucun style. |
| Mois | Synthèse en pastilles (publiés, brouillons, 🌴, points) sans créneaux lisibles, sans heures ni effectif, couleur d'absence arbitraire. |
| « 2 pointages historiques » | **Un seul** est réellement en anomalie (n° 27). Le second (n° 1314, 26/10 22:00 UTC) était un faux positif de ma requête approximative du lot 3 (elle supposait l'heure d'été pour tout octobre). |
| Captures `docs/bmad/ux4-779/` modifiées | Écrites par le spec ux4 lors de mes exécutions du 23/11 (18 h, horodatage des fichiers) ; les autres datent du 14/11. Le spec écrivait toujours dans ce dossier suivi par Git. |

## 2. Durées : ce qui est distingué

| Notion | Où | Exemple nuit du 28 → 29 mars 2026 (Paris) |
|---|---|---|
| Heure locale de début / fin | `start_at` / `end_at` (heure murale), affichées telles quelles | 22:00 – 06:00 |
| Fuseau du lieu | `timezone` du créneau (lieu, sinon marché) | Europe/Paris |
| Instants réels | `ShiftTime::startInstant / endInstant` ; navigateur `wallToInstant(dt, tz)` (Intl, indépendant du fuseau du navigateur) | 21:00Z → 04:00Z |
| Durée écoulée | `ShiftTime::durationMinutes` = `elapsed_minutes` (semaine) ; navigateur `shiftElapsedMinutes` | **7 h** (9 h le 25 oct., 8 h une nuit ordinaire) |
| Durée de travail | `Shift::plannedWorkMinutes` = écoulée − pause = `work_minutes` / board `planned_minutes` ; navigateur `shiftMins` | 7 h − pause |

Appliqué : blocs, totaux par personne / jour / groupe, résumé de semaine, frise Jour, Mois (durée serveur), validateur des règles (durée et repos en instants), export (durée réelle, heures murales). Un bloc de nuit de changement d'heure porte une icône « changement d'heure » avec la durée réelle.

## 3. E2E `ux4 › créneau créé`

Le scénario rejoue désormais l'interaction métier : refus 422 `overstaffing_requires_confirmation` → le dialogue « Dépassement du besoin » est visible → confirmation (motif si la règle l'exige) → la **même** écriture est rejouée avec la signature du serveur (vérifiée dans la requête) → 201 / 200. Appliqué à la création et à la modification. Aucune règle serveur n'a été touchée.

## 4. Structure du planning

`index.vue` 5 935 → 3 488 lignes (≈ 2 950 de script : état, chargements, écritures, glisser-déposer, annuler/rétablir — le moteur de la page) ; le gabarit ne fait plus qu'assembler :

| Composant | Rôle |
|---|---|
| `_ShiftMenu` | menu contextuel unique d'un créneau |
| `_ShiftDrawers` | créer / modifier un créneau, création groupée |
| `_TemplateLibrary` | modèles, tâches types, semaines types (bibliothèque, éditeur, application) |
| `_PreparePickers` | « Préparer ma semaine », sélecteur rapide d'une case vide, import des modèles métier |
| `_TouchMoves` | fantôme de glisser, « Déplacer vers… », coller sur une personne |
| `_PlanningDialogs` | copie de semaine, application groupée, sureffectif, remplacement, publication, besoin en ligne |
| `_CoverageDrawer` | détail du jour (activités), besoins de couverture |
| `_LocationDrawer`, `_ConfirmDialogs` | lieux ; suppressions / annulation / conflit concurrent |
| `_DayAgenda`, `_TemplatesTab` | vue Jour (frise ou agenda), liste des modèles |
| (lot 3) `_WeekToolbar`, `_WeekPalette`, `_WeekGrid`, `_DayTimeline`, `_MobileDay`, `useWeekBoard`, `planningContext` | inchangés |

**Styles** : `_planning.scss` est chargé **une seule fois** (non scoped) par la page — vérifié dans le build : un seul fichier CSS contient ses règles (5 avant). Toutes ses classes sont préfixées (`plan-` / `planning-`, `legend-dot` → `plan-legend-dot`) ; les fenêtres téléportées sont stylées. Là où le planning ajuste un composant Vuetify (tableau, bouton de menu, case à cocher), le sélecteur a le même poids que la règle Vuetify (`.v-table.planning-grid`, `.plan-shift .plan-shift__menu`) — sans `!important` ajouté. Une régression intermédiaire (bloc rétréci par le bouton de menu redevenu non absolu) a été vue en capture et corrigée.

## 5. Vue Mois

Usages conservés : mêmes données que la vue Jour (tableau d'agenda, même périmètre) + couverture quotidienne, filtres partagés, navigation de mois, clic sur un jour → vue Jour, crochets E2E `month-*`. Ajouts :
- bande AppStatStrip du mois : heures planifiées, créneaux publiés (+ brouillons), absences (jours), jours en déficit, alertes ;
- dans chaque jour : les 3 premiers créneaux (heure + personne, brouillon en pointillés, lune pour la nuit, « + n autre(s) »), heures et effectif (durée serveur), couverture affectés / requis ;
- absences : icône du thème et ton « info » (comme la semaine) au lieu d'un emoji et d'une couleur arbitraire ;
- tablette / téléphone : compteurs seulement (les créneaux sont masqués sous 960 px) ; clair / sombre.

## 6. Pointage historique (Company n° 1)

| | |
|---|---|
| Pointage | **n° 27**, Bob (employé 3), source manuelle, statut `on_break` (toujours ouvert) |
| Entrée (UTC) | 2026-10-20 22:39:34 |
| Date enregistrée | 2026-10-20 (jour UTC) |
| Date locale attendue | **2026-10-21** (00:39 à Paris) |
| Cause | avant ADR-893, `date` = jour UTC de l'entrée |
| Feuilles de temps | aucune période ne couvre ces dates (rien de validé ni de verrouillé) |
| Effets | listé au 20/10 dans les exports de pointages et dans « pointage resté ouvert depuis le 20 oct. » (Vue RH, demandes) ; serait compté au 20/10 si une feuille de temps était générée |

**Procédure réversible** : `php artisan workforce:regularise-time-entry-dates --company=1` (simulation : liste, aucune écriture) → `--apply --ids=27` (sauvegarde JSON écrite d'abord dans `storage/app/private/regularisations/`, mise à jour de la seule colonne `date` en transaction, journal d'audit `time_entry.date_regularised` ; refus si le pointage est dans une période approuvée ou verrouillée ; l'instant n'est jamais modifié) → `--revert=<sauvegarde>` (restaure si la date est encore celle régularisée, audit `…_reverted`). **Rejoué sur le clone** : simulation → application (date 21/10, audit) → restauration (20/10, audit). Test `Adr8931RegulariseTimeEntryDatesTest`. **Rien n'a été appliqué sur `leezr`** : décision et autorisation distinctes requises.

## 7. Recette finale

| Contrôle | Résultat |
|---|---|
| Semaine / Jour / Mois / Postes | clair et sombre, ordinateur, tablette, téléphone (captures `lot31/after`) ; 0 erreur console sur le planning |
| Regroupements | équipe, site, poste, aucun : 52 lignes à chaque fois |
| Mode Tous | 52 collaborateurs (leezr.test et clone) |
| Nuit | 22:00 → 06:00 créé (201), lune, frise jusqu'à 24 h |
| Changement d'heure | nuit du 27 → 28 mars 2027 : bloc « 7 h » + icône, total 7 h — identique avec un navigateur en Paris, New York et UTC |
| Sureffectif | dialogue détaillé, confirmation → 201 (Postes et ux4) |
| Glisser / copier-coller / annuler-rétablir / publication | OK (vendredi → samedi, collage annulé puis rétabli, 2 brouillons → 0) |
| Modification concurrente | 409 + « leur version / la vôtre » |
| Droits | lecteur : 3 personnes, aucune création, API 403 ; compte sans planning : 403 ; autre société : 403 |
| Salarié | Bob voit son créneau de nuit en heure de Paris |
| Polling `leezr.test` | 75 s observées : `/api/live/events` toutes les ~15 s, **aucun flux SSE**, aucune écriture, indicateur « Actualisé il y a … » |
| Console / réseau | seule erreur observée : `/favicon.ico` 404 sur la page de connexion (antérieure, hors planning) |

**Tests** : PHP complet 5 031 réussis, 0 échec, 13 ignorés ; JS 70/70 sous UTC, Europe/Paris et America/New_York (dont `shift-durations.test.mjs`) ; E2E planning (clone) **38 réussis, 0 échec, 1 ignoré** (`UX4 salariée mobile` s'ignore lui-même quand Alice a déjà un pointage). Build vert.

## 8. Risques résiduels

1. Le contexte partagé expose ~380 clés : simple et sans duplication, mais tout sous-composant peut tout lire ; à resserrer par domaine si un composant est réutilisé ailleurs.
2. `_TemplateLibrary` (1 183 lignes) regroupe trois bibliothèques ; découpable si elles évoluent.
3. `_planning.scss` étant global, une nouvelle classe non préfixée fuirait : la convention `plan-` est notée en tête du fichier.
4. Pointage n° 27 non régularisé (autorisation requise) ; il reste aussi ouvert depuis le 20/10 (à clore par le parcours normal).
5. `favicon.ico` 404 à la connexion (hors périmètre).
