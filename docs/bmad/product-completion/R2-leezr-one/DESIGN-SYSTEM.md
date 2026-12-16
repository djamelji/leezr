# D1 — Système de design LEEZR ONE (évolution de MF-DS)

- **Base** : `docs/bmad/M-F/MF-DS-design-system.md` (jetons `--lz-*`, gabarits canoniques) et `MF6-ART-DIRECTION.md` (trois surfaces, un accent rare, chrome discret, point Leezr).
- **Ce n'est pas un système concurrent** :
  - les gabarits MF-DS restent (Page, Liste/tableau, Fiche, Enjeux, File de travail, Cockpit, Dialogue) ;
  - LEEZR ONE redessine leur rendu et complète les composants qui manquaient (§3).
- **Implémentation** :
  - composants `App*` existants (`AppPageHeader`, `AppStatStrip`, `AppDialog`, `AppDrawer`, `AppEmptyState`, `AppFormSection`, `AppSettingsGroup`, `AppStatusText`, `LiveIndicator`, `lz-rows`, `lz-section-layout`) ;
  - couche `.lz-one` lisant les jetons ;
  - rien dans `@core/` ni `@layouts/`.

**Feuilles** :
- `composants-light.html/.png` et `composants-dark.html/.png` (1440, pleine page) ;
- planches d'étude dans `etude/`.

## 1. Jetons

Ils sont tous produits par `buildPalette(mode, marque, surcharges)` (`resources/js/core/theme/palette.js`). Les dérivés sont calculés avec les fonctions du même moteur (`mix`, `ensureContrast`, `onColor`).

| Jeton | Clair | Sombre | Source | Justification si nouveau |
|---|---|---|---|---|
| `--canvas` | **#F3F2F7** (proposé) | #25293C | `background` (surcharge existante) | — (valeur seulement : panneau/canevas 1,07 → 1,11) |
| `--panel` | #FFFFFF | #2F3349 | `surface` | — |
| `--inset` | #EAE9EF | #202334 | **nouveau** = `mix(background, on-surface, .045)` / `mix(background, #000, .14)` | troisième niveau de surface MF-6 (recherche, onglets, tuiles, colonne de fiche) ; aucune teinte existante n'est sous le canevas |
| `--line` / `--line-soft` | #E6E6E8 / #F0F0F1 | #484B61 / #3F4258 | **nouveau** = `mix(surface, on-surface, .12/.07)` | remplace `rgba(border-color, .12)` : un filet opaque se mesure (`paletteChecks`) et ne change pas selon le fond qu'il traverse |
| `--text` | #2F2B3D | #E1DEF5 | `on-surface` **à opacité 1** | — (cause n° 1 du diagnostic de netteté) |
| `--strong` | #1B1830 | #FFFFFF | encre du moteur | titres |
| `--muted` | #696772 | #AFAEC5 | **nouveau** = `ensureContrast(mix(text, surface, .3), inset, 4.5)` | remplace `medium-emphasis-opacity` : garanti ≥ 4,5:1 sur les trois surfaces |
| `--primary` / `--primary-hover` / `--on-primary` | #5D50E6 / #5045C6 / #FFF | #9B93F0 / #A7A0F2 / #1B1830 | `primary`, `primary-darken-1`, `on-primary` | — |
| `--brand-tint` (+ `-line`, `--primary-on-tint`) | #F4F3FD | #404264 | **nouveau** = `mix(surface, primary, .07/.16)` | fond rare de l'offre, de la sélection et de la ligne sélectionnée ; remplace `--lz-tint` alpha |
| `--ink` (`--rail` dans le générateur) | #191634 | #131126 | `contrast` | bandeau « Votre journée », bannière du catalogue, panneau d'inscription : la signature LEEZR ONE |
| `--nav*` | surface du thème de la nav | idem | `surface` du thème clair ou sombre selon `semi_dark` / `theme` | **pas une couleur choisie** : suit les réglages (§2) |
| `--success/info/warning/error` (+ `-tint`) | #177340 · #00707D · #8F5926 · #B8373A | #42CE80 · #33C8DA · #FF9F43 · #FF9B9E | `statusColor()` | — |
| `--id-*` (identité de module) | bleu #2F5FD0, vert, violet, sarcelle, ambre = états | idem sombre | **nouveau** | tuile d'icône par module, non textuelle (≥ 3:1 sur sa teinte) ; à formaliser comme `module.identity` du manifeste plutôt qu'en dur |
| `--safe-*` | `env(safe-area-inset-*)` | — | CSS | iPhone : barre basse et feuilles |

Tous les couples texte/fond sont **≥ 4,5:1**. C'est contrôlé par `checks()` (`_generateur/contrast.json` : minimum 4,60 en clair, 4,53 en sombre, 4,50 en sarcelle sombre). Le contrôle porte aussi sur chaque nœud de texte rendu par `scan.cjs`, avec 0 échec sur 27 HTML, à 1440 et 390.

À intégrer : les nouveaux jetons dans `buildPalette`, et leurs couples dans `paletteChecks`.

## 2. Navigation : elle suit les réglages existants, aucune couleur en dur

Réglages lus dans `resources/js/pages/platform/settings/_SettingsTheme.vue` et `app/Core/Theme/ThemePayload.php` : `theme` (light/dark/system), `skin` (default/bordered), `primary_color`, `layout` (vertical/horizontal), `nav_collapsed`, `semi_dark`, `navbar_blur`, `content_width` (boxed/fluid), `palettes`. Aucun réglage n'est retiré.

| Réglage | Rendu LEEZR ONE | Fichier |
|---|---|---|
| light · `semi_dark` off (**défaut plateforme**) | nav = surface claire, actif = teinte de marque + texte primaire (règle MF-DS) | `accueil-nav-claire` |
| light · `semi_dark` on | nav = surface du thème **sombre** (Vuexy `VThemeProvider` thème opposé, `useSkins.js`) : #2F3349 | `accueil-light` (et toutes les maquettes « light ») |
| dark | nav = surface sombre | `accueil-dark` |
| `nav_collapsed` | rail de 80 px, icônes seules + infobulle, point Modules conservé | `accueil-nav-reduite`, `-claire`, `accueil-dark-nav-reduite` |
| `layout: horizontal` | marque + société dans la barre haute, barre de nav horizontale ; `semi_dark` sans effet (désactivé dans les réglages) | `accueil-nav-horizontale` |
| `skin: bordered` | panneaux à filet, sans ombre | `accueil-skin-bordee` |
| `primary_color` | toute la marque, l'encre et l'accent suivent | `accueil-light-marque-teal` |
| `content_width` | boxed (1240, aligné) / fluid | `accueil-light-1920`, `accueil-largeur-fluide-1920` |

Synthèse : `etude/personnalisation.png`.

**Conséquence assumée.** Le rail « encre » des croquis (#191634) n'est plus la nav. En semi-sombre, la nav prend #2F3349 ; l'encre `contrast` reste la signature du **contenu** (bandeau, bannière, inscription).

Pour retrouver exactement le rail des croquis, la plateforme peut surcharger la `surface` sombre. Cela change aussi les cartes du thème sombre : c'est une décision du propriétaire, je ne l'ai pas prise.

## 3. Composants canoniques (feuille `composants-*.png`)

| Composant | Règle | Base existante |
|---|---|---|
| Navigation et barre haute | nav 264 (rail réduit 80), entrées de 44 px ; barre haute de 64 px, opaque, **sans** `backdrop-filter`, 3 actions (recherche, notifications, compte) ; mobile : barre basse de 5 entrées + feuille « Plus », zones sûres | `VerticalNav` (layouts), `themeConfig` |
| Tableau et filtres | lignes de 56 px, 13–14 px ; en-tête en casse de phrase ; montants tabulaires à droite ; recherche à gauche, filtres actifs en puces retirables ; sélection → barre d'actions groupées ; pagination « 1–4 sur 42 » | gabarit MF-DS Liste/tableau, `lz-rows` |
| Actions contextuelles | action principale selon l'état dans la ligne, les autres dans un menu ⋮ (désactivées avec leur raison, destructive à part) ; le même composant pour la liste et la fiche | `_InvoiceActions.vue` (MF-DS Fiche) |
| Formulaire | sections à 2 colonnes (titre + phrase / champs) ; aide sous le champ et « ? » dépliable ; états focus, erreur, désactivé (valeur imposée par la convention) ; barre d'enregistrement seulement s'il y a des modifications | `AppFormSection`, `AppSettingsGroup` |
| Dialogue | décision courte ou confirmation (≤ 3 champs) ; titre = question, phrase de conséquence, action nommée (« Mettre fin au contrat ») ; le reste en page ou `AppDrawer` | `AppDialog`, `AppConfirmDialog` |
| Notifications | toast = un fait + au plus une action, jamais pour une erreur bloquante ; centre : non lu = point primaire | `notifications` |
| Vide | ce qui manque + la première action utile (« Copier la semaine dernière ») | `AppEmptyState` |
| Chargement | squelette de la forme exacte (mêmes hauteurs, 0 décalage), animation coupée sous `prefers-reduced-motion` | — (à ajouter à `AppEmptyState` / listes) |
| Erreur | ce qui ne marche pas, ce qui marche encore, « Réessayer » ; erreur partielle (« 2 sources indisponibles sur 9 ») = `unavailable` des builders | `HomePrioritiesBuilder` `unavailable` |
| Emplacement commercial | fait réel + offre compatible, étiqueté « Offre », masquable, une action, jamais avant le travail ; une ligne compacte sur téléphone | — |
| Limite atteinte | à l'endroit du blocage (ajout d'une personne), jauge, brouillon conservé, « Comparer les abonnements » | `MemberQuota` |
| Fiche module | identité, bénéfice, faits, dépendances (`requires`) ; colonne : **Formule / Activation / État**, montant au prorata avant validation, une action | `ModuleCatalogReadModel` |
| Boutons | principal, discret, texte, destructif × repos, survol, focus visible, actif, désactivé, chargement | presets Vuetify |
| Statuts | point + mot ; plein = fait, anneau = à faire, anneau gris = non concerné | MF-6 |

### Trois dimensions d'un module (« Mes modules », fiche, catalogue)

| Dimension | Langage visuel | Valeurs | Source |
|---|---|---|---|
| Disponibilité commerciale | **étiquette** (contour) | Inclus dans votre formule · En option · Sur devis · Formule supérieure | `is_included`, `purchase_mode` (plan/addon/sales), `pricing_mode` (`contact_sales`), `locked_plan` (`ModuleDisplayState`) |
| Activation | **interrupteur** + mot | Activé · Non activé | `is_active` (`ModuleGate::isActive`), `activation_state` |
| État opérationnel | **point Leezr** + mot (seulement si activé) | En service · À configurer · Indisponible | `setup_status` (`ModuleSetupService::status` : ready / to_configure / needs_review / suspended), `market_not_ready` |

Les compteurs sont calculés à partir des mêmes lignes : la maquette montre 9 modules = 6 en service + 1 à configurer + 1 indisponible + 1 non activé, et l'onglet « Mes modules » indique 9.

**Modules non qualifiés.**
- Un module dont `purchasable` est faux (`ModuleCommercialPolicy::isPurchasable` : statut `available` + `is_listed` + `is_sellable` + `addon_pricing`) n'a **ni prix ni action d'achat**. Il apparaît sous « En préparation », ou il est retiré (`ModuleCatalogReadModel.php:75-81`).
- **Discipline** n'a pas de `commercialStatus` dans son manifeste (`WorkforceDisciplineModule.php:19-49`), donc il vaut `available` par défaut. Sa qualification dépend donc **uniquement** de la base (`platform_modules`), et aucun seeder ne la fixe.
- C'est un écart à corriger côté produit : déclarer `commercialStatus: 'preview'` tant que la qualification juridique n'est pas faite. La maquette ne le présente jamais à la vente.

### Catalogue à l'échelle

Recherche, domaines avec compteurs, tri, 6 lignes puis « Afficher 6 solutions de plus » (« 6 sur 24 »), section « En préparation ».

Aujourd'hui, le catalogue réel a une recherche mais pas de pagination, et un filtre par catégorie présent dans le code mais non utilisé (`pages/company/modules/index.vue:80, 261-276`).

## 4. Typographie (planches `etude/typographie-*.png`, `etude/echelle-typographique.png`)

Polices disponibles **localement** : Poppins (`resources/fonts/poppins`, TTF 300–700) et Inter (woff2 variable OFL, trouvé dans le paquet d'une application installée, lu sur place pour l'étude, non copié).

**Manrope et Plus Jakarta Sans : absents de la machine** (ni `@fontsource`, ni `resources/fonts`, ni installés). Ils ne sont pas comparés, et rien n'a été téléchargé.

| Critère | Poppins | Inter |
|---|---|---|
| Chiffres tabulaires | **non** : `tnum` sans effet (« 1111 » 51 px contre « 0000 » 100 px à 40 px) ; les montants ne s'alignent pas | **oui** (104 / 104 px) |
| Lisibilité 12–14 px | large, ouverte ; `I`, `l` et `1` proches ; chasse large (les libellés longs passent à la ligne plus tôt) | plus haute, plus étroite, `I`, `l` et `1` distincts |
| Graisses | 9 fichiers statiques | variable 100–900 |
| €, accents FR, œ/Œ, « − », « ’ » | couverts | couverts |
| Poids | ≈ 150 Ko par graisse en TTF (≈ 600 Ko pour 4) ; Google : par graisse | latin 47 Ko + latin-ext 83 Ko pour **toutes** les graisses |
| Rétina (DPR 2) | net | net (pas de différence de rendu ; la différence est de dessin) |

**Recommandation.**
- **Inter pour l'interface** : corps, tableaux, chiffres, avec `font-variant-numeric: tabular-nums` effectif.
- **Poppins 700 seulement pour le mot-symbole « leezr. »** (identité validée).
- Inter est servie en local par le réglage Typographie existant (`active_source: local`).

La décision appartient au propriétaire et à ChatGPT. Un point est à corriger dans tous les cas : la mention « chiffres tabulaires partout » du README précédent était **fausse avec Poppins**.

**Échelle canonique** : 42/50 vitrine · 34/42 mot-symbole · 32/40 titre · 36/44 chiffre clé · 28/36 bannière · 20/28 section · 16/24 bloc · 14/22 corps (400) et libellés (500) · 13/20 méta · 12/18 légende. Graisses 400, 500 et 600 ; pas de 550 ni de 650 ; pas de `clamp()` en vw.

## 5. Couleur, espacements, mesures

- **Couleur** : `etude/colorimetrie.png` compare le canevas actuel, le canevas proposé et le thème sombre, avec les contrastes mesurés.
- **Espacements et mesures** : `etude/espacements-mesures.png`.
  - Grille de 4 px.
  - Hauteurs : bouton 44 (compact 36), champ 44 (52 à l'inscription), ligne dense 56, ligne de liste 64–72, nav 44, barre haute 64, barre basse 56 + zone sûre.
  - Rayons : 6 (étiquettes, focus), 10 (contrôles), 14 (panneaux), 20 (bandeau, dialogue).
  - Icônes Tabler 20 px, à la couleur du texte.

## 6. Décisions ouvertes (propriétaire / ChatGPT)

1. Police d'interface Inter (recommandée) ou Poppins sans chiffres tabulaires.
2. Canevas clair #F3F2F7 : surcharge par plateforme ou nouvelle valeur par défaut du moteur.
3. Valeur par défaut de `semi_dark` : off aujourd'hui, alors que l'identité validée était dessinée en sombre.
4. Valeurs par défaut de `navbar_blur` (cause n° 5 du diagnostic) et de `content_width`.
5. `commercialStatus` de Discipline et de toute addon non qualifiée.
