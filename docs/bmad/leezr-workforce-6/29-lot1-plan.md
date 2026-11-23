# Workforce 6.0 · 29 — Lot 1 : plan technique (cohérence du design system)

> 2026-11-23 · avant exécution. Référence : audit `27-…` section D, lot 0 `28-…`.

## 1. Conventions de référence (Leezr 5.0, réellement utilisées)

| Domaine | Référence en usage | Où |
|---|---|---|
| En-tête de page | `AppPageHeader` (surtitre = famille de navigation `l7.family.*`) | toutes les pages L7 |
| Indicateurs | **`AppStatStrip`** : une surface, cellules séparées par des filets, 2–5 colonnes, 2 sur mobile, tons sémantiques, aide | Mon espace, Signatures, Documents/Conformité, Platform entreprises |
| Indicateur riche (tendance, graphe) | `AppKpiTile` (widgets) | tableaux de bord |
| Cartes | `VCard` + `lzr-card` / `lzr-card--flat` / `--raised` / `--active` (styles.scss) | partout |
| Grilles de cartes | `VRow.card-grid card-grid-{xs…lg}` | accueil, listes |
| Statuts | `AppStatusChip` (tons), `StatusChip` (domaines) | partout |
| Tiroirs | `AppDrawer` (en-tête Vuexy, pied `app-drawer-actions` « Annuler · action ») | créations / éditions |
| Dialogues | `AppDialog` | confirmations, saisies courtes |
| Formulaires | `AppTextField`, `AppSelect`, `AppTextarea`… (wrappers Vuexy) | partout |
| Couleurs | thème Vuetify : `rgb(var(--v-theme-<sémantique>))`, `rgba(var(--v-theme-on-surface), var(--v-*-opacity))`, `--v-border-color` ; couleurs métier stockées (modèles, catégories) | — |
| Rayons / élévations | rayons Vuetify des composants ; `lzr-card--raised` pour l'élévation | — |

## 2. Classement des anomalies (périmètre Workforce + Company)

| Anomalie | Emplacement | Classement | Action |
|---|---|---|---|
| Tuiles cliquables maison `.cockpit-kpi` | `workforce/cockpit.vue` | à remplacer | `AppStatStrip` sélectionnable |
| Tuiles `.reg-tile` | `workforce/contracts/index.vue` | à remplacer | `AppStatStrip` sélectionnable |
| Cartes `.hr-overview__card` | `workforce/settings/[tab].vue` | à remplacer | `VCard lzr-card--flat` + `VCardItem` |
| Étapes `.tp-step`, cartes `.tp-policy`, `.tp-empty` | `settings/_TimeTrackingSection.vue` | à remplacer | `AppStatStrip` (cascade) + `VCard lzr-card--flat` |
| Bandeau `.posts-week`, tuiles `.posts-tile` | `planning/_PostsView.vue` | à remplacer / restructurer | `AppStatStrip` sélectionnable ; tuiles = `VCard lzr-card--flat` |
| Cartes `.plan-post-card` (Par postes) | `planning/index.vue` | à restructurer | même bloc créneau que la grille par salariés (`.plan-shift__body--block`) |
| Teintes `hsl(...)` calculées (avatars, postes) | `planning/index.vue` | à remplacer | palette sémantique du thème (`VAvatar color/variant tonal`), lisible clair/sombre |
| Couleurs de statut en dur `#1f8a54 / #c23b3b / #8691a8` (repli de couleur de créneau) | `planning/index.vue` `shiftHex` | à remplacer | `rgb(var(--v-theme-success / error / secondary))` |
| Légende `style="background:#7367f0"…` | `planning/index.vue` | à remplacer | classes à couleur du thème |
| Palette de choix de couleur de modèle (12 hex), couleur par défaut d'un modèle / d'une catégorie | `planning/index.vue` | **à conserver** | couleur MÉTIER choisie et stockée par l'entreprise |
| `!important` du bloc « ADR-882 refonte visuelle » (14) | `planning/index.vue` | à restructurer | fusion dans les règles d'origine, suppression des surcharges |
| `!important` sur padding de cellules de `VTable` (3), états de dépôt (3), curseur global de glisser (2) | `planning/index.vue` | à vérifier / conserver si nécessaire | justifier un par un |
| `!important` d'impression | `billing/invoices/[id].vue` | conserver | styles d'impression |
| Largeurs en ligne `min-inline-size`/`max-inline-size` des champs de filtre | `planning/index.vue` et autres | conserver | contrainte de mise en page d'un contrôle, aucune classe équivalente |
| `planning/index.vue` 7 444 lignes | — | à restructurer | extraction progressive (voir 3) |
| Prototypes `design-lab/*` | `pages/company/design-lab` | hors périmètre | pages devOnly de prototypage (ADR-854) |

## 3. Restructuration du planning (sans toucher au moteur)

1. `planning/usePlanningVisuals.js` : fonctions pures de format et de couleur (heures, durées, couleur d'un créneau, ton d'un service / poste) — aujourd'hui en tête du fichier.
2. `planning/_PostsGrid.vue` : corps de la grille « Par postes ».
3. `planning/planning.scss` : feuille de style de la page (≈ 500 lignes) sortie du composant (`<style scoped src>`), nettoyée des surcharges.
4. Le reste (grille par salariés, glisser-déposer, sélection, copier-coller, annuler / rétablir, modèles, couverture) : laissé en place dans ce lot ; découpe complète au lot 3 (prérequis documenté) — un découpage plus profond sans changer le comportement exige un filet E2E dédié.

## 4. Extension d'`AppStatStrip` (pas de nouveau composant)

Champs d'item ajoutés, tous facultatifs : `sub` (complément de valeur), `active` ; prop `selectable` (cellules = boutons, `aria-pressed`, événement `select(key)`), prop `loading` (squelette). Rétrocompatible : les usages actuels ne changent pas.

## 5. Risques et validation

- Risques : sélecteurs E2E `data-test` des tuiles (conservés sur les cellules) ; contraste des couleurs de créneau en sombre ; régression du planning (glisser-déposer, menus) après extraction.
- Validation : build, suite complète, recette `leezr.test` (Owner, Alice, Bob) desktop / 768 / 390 px, clair / sombre, console et réseau, 52 fiches actives en mode Tous, glisser-déposer sur le clone `leezr_recipe_lot0` uniquement (aucune écriture sur `leezr`).
