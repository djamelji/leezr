# Workforce 6.0 · 30 — Lot 1 : cohérence du design system (rapport)

> 2026-11-23 · ADR-891 · local, non poussé, non déployé. Plan : `29-lot1-plan.md`. Ce lot est une harmonisation et une restructuration, **pas** la refonte visuelle finale (lots suivants).

## 1. Composants réutilisés / étendus / supprimés

| | |
|---|---|
| Étendu (rétrocompatible) | **`AppStatStrip`** : `selectable` (cellules boutons, `aria-pressed`, événement `select`), `loading` (squelette), `columns`, item `sub` / `subTone` / `active` / `dataTest` / `toneValue`, ton `error` et `primary` |
| Réutilisés | `VCard` + `lzr-card--flat` / `lzr-card--active`, `VRow.card-grid`, `VCardItem`, `VAlert`, `VList`, `AppEmptyState`, `AppDrawer` (ADR-890), `useTheme` de Vuetify |
| Variantes supprimées (8) | `.cockpit-kpi` (Vue RH), `.reg-tile` (Contrats), `.hr-overview__card` (Réglages RH), `.tp-step` / `.tp-policy` / `.tp-empty` (Suivi du temps), `.posts-week` / `.posts-tile` (Planning Postes), `.plan-post-card` (Par postes → même bloc créneau que la grille par salariés), `.integ-att` (Intégrations), grille de chiffres du bus d'événements (Platform) |
| Nouveaux modules (code extrait, pas de composant visuel nouveau) | `modules/company/workforce/planningVisuals.js` (formats et couleurs du planning), `modules/company/workforce/usePlanningUndo.js` (annuler / rétablir) |

## 2. Planning restructuré

| | Avant | Après |
|---|---|---|
| `planning/index.vue` | 7 444 lignes | 6 886 lignes |
| Styles | dans le composant | `planning/_planning.scss` (`<style scoped src>`), 480 lignes, nettoyées |
| Formats / couleurs | redéfinis dans la page | `planningVisuals.js` (partagé) |
| Annuler / rétablir | dans la page | `usePlanningUndo.js` (comportement identique, dialogue de sureffectif rappelé par la page) |
| Bloc créneau | règles d'origine + surcharge ADR-882 en `!important` (14) | une seule définition fusionnée |
| Teintes calculées `hsl()` | avatars de service, postes | tons sémantiques du thème (`VAvatar color variant="tonal"`) |
| Couleur de repli d'un créneau | `#1f8a54 / #c23b3b / #8691a8` | `rgb(var(--v-theme-success / error / secondary))` |
| Calendriers (Jour, Mois, Congés) et légendes | hex du thème Vuexy en dur (ne suivent pas le sombre) | couleurs lues dans le thème Vuetify courant (FullCalendar) ou classes à jetons |

Le moteur (glisser-déposer, sélection, copier-coller, couverture, modèles) n'est pas réécrit. Découpe complète (grille, mobile, modèles) : lot 3, avec filet E2E dédié.

## 3. Styles arbitraires (pages Company, base de l'audit 27)

| Mesure | Audit 27 | Après lot 1 |
|---|---|---|
| Couleurs hexadécimales | 86 | 61 |
| `hsl()` calculés | 9 | 0 |
| `!important` | 41 | 29 |
| Styles en ligne | 119 | 108 |
| Variantes de tuiles indicateurs | 6 (+2 trouvées : intégrations, bus) | 0 |

**Exceptions justifiées (conservées)** :
- Couleurs MÉTIER choisies et stockées par l'entreprise : palette de couleurs des modèles de créneau (12), couleurs par défaut d'un modèle / d'une catégorie, couleurs par type d'activité (`_ActivityDay`).
- Couleurs de marques de cartes bancaires (`billing`), prototypes `design-lab` (pages devOnly, ADR-854).
- `!important` restants : padding de cellule face à la règle `VTable` (plus spécifique), états de dépôt / sélection face à l'utilitaire `bg-light` (lui-même `!important`), curseur global pendant un glisser, marge du contrôle de sélection Vuetify, hauteur minimale `card-grid` d'une colonne vide du cockpit, styles d'impression des factures — chacun commenté.
- Largeurs `min-inline-size` / `max-inline-size` en ligne des champs de filtre : contrainte de mise en page d'un contrôle, sans classe équivalente.

## 4. Validation sur le vrai `leezr.test` (Owner, Bob)

- **69 captures** (14 avant, 55 après) (`captures/lot1/before`, `captures/lot1/after`) : Vue RH, Contrats, Réglages RH (général, suivi du temps), Planning (semaine par salariés, par postes, jour, mois, postes), Intégrations, Conformité documentaire, Congés (calendrier), portail salarié (accueil, Mon activité) — bureau 1440 px, tablette 768 px, mobile 390 px, clair et sombre (le sombre est appliqué dans la page sans modifier la préférence du compte). **0 erreur console / réseau, 0 débordement horizontal.**
- Défauts trouvés et corrigés pendant la recette : tableau « Par poste » coupé sur mobile (liste sur téléphone), valeurs longues colorées de la cascade et du bandeau des jours (neutres), pastille isolée des tuiles de besoin.
- **Interactions** (clone `leezr_recipe_lot0`, aucune écriture dans `leezr`) : 52 lignes en mode Tous, page chargée en 1,26 s ; glisser-déposer d'un brouillon (PUT 200) puis Ctrl+Z (undo 200, créneau revenu) ; « Par postes » ouvre le détail ; bandeau des jours sélectionnable (`aria-pressed`) ; tuile de besoin → 38 personnes disponibles. 0 erreur.
- Polling du lot 0 intact (aucun flux SSE ouvert), RBAC inchangé, aucune migration.

## 5. Tests

- Suite complète après la dernière modification : **5 023 réussis, 0 échec, 13 ignorés**.
- Build frontend OK. Lint des fichiers nouveaux OK (une règle de ligne vide préexistante en tête d'`AppStatStrip`).

## 6. Restant (lots suivants)

1. Découpe complète de `planning/index.vue` (grille par salariés, agenda mobile, onglet Modèles, couverture) — lot 3, avec E2E.
2. Styles en ligne de pages hors Workforce (`roles`, `billing`, `support`, `catalogs`) et `!important` des factures : non traités (hors priorité de ce lot).
3. `planning/_planning.scss` contient encore des règles historiques à rationaliser lors de la refonte visuelle du planning.
4. Pages Platform : seule la supervision du bus a été harmonisée ; non vérifiée en navigateur (pas d'opérateur Platform de recette sur `leezr`, compte Platform n° 1 interdit).
5. Refonte visuelle « premium » : lots 2 à 6.
