# Diagnostic de netteté : Leezr réel contre maquettes LEEZR ONE

- **Date** : 2026-12-16. Diagnostic seulement : aucun code modifié.
- **Méthode**
  - Captures Playwright (canal `chrome`, dépôt `leezr`) de l'application réelle sur le clone de recette `http://127.0.0.1:8983`, compte `owner@leezr.test`. Mot de passe obtenu selon la logique exacte de `tests/e2e/helpers.js` (`AUDIT_PASSWORD_FILE` absent, donc valeur par défaut) ; il n'est imprimé nulle part.
  - Maquettes capturées aux mêmes dimensions.
  - Mesures `getComputedStyle` dans les deux cas : `_generateur/` et le script de mesure décrit plus bas.
- **Captures** (`nettete/`)
  - `reel-{home,modules}-{2560,1920,1440,1440@2x,1280,1024,390,390@2x}.png`
  - `maquette-{home,modules,catalogue}-…png`, aux mêmes tailles
  - `cote-a-cote-{home,modules}-<taille>.png` : comparaison côte à côte en pixels réels ; les versions @2x sont composées avec un facteur d'échelle 2
- **Limite** : une seconde sonde (couleurs de texte, sources de police) a été refusée par le serveur avec un 429 (limitation de connexion partagée avec l'autre agent). Je n'ai pas contourné la limite. Les mesures ci-dessous viennent de la première session et du code.

## Constat global

Rien n'est **flou** au sens technique.
- Aucun `zoom`, aucune `transform` d'échelle, aucun `filter` sur le contenu.
- Aucune image agrandie : `document.images` ne contient aucune image visible sur `/home` et `/company/modules`.
- La police est chargée (Poppins 400/500/600/700 `loaded`).
- `-webkit-font-smoothing: antialiased` est appliqué partout, comme dans la maquette.

À DPR 2, le texte réel est aussi net, pixel pour pixel, que celui de la maquette. L'impression de « moins net / moins bien mis en page » est **perceptive**. Elle vient de la couleur du texte, de la hiérarchie, des surfaces et de la composition, pas du rendu.

Les causes ci-dessous sont classées par impact visuel.

## Causes classées

| # | Cause | Mesure | Preuve (code) | Impact |
|---|---|---|---|---|
| 1 | **Le texte courant est gris translucide, pas à l'encre.** Le corps, `text-body-1/2` et les cartes s'affichent à 70 % d'opacité. Les titres sont à 90 %. Sur le canevas, un trait alpha se fond dans le fond et les glyphes paraissent plus fins et moins contrastés. | `body` calculé : `rgba(47,43,61,0.7)` (≈ #6D6B77, 4,9:1). Maquette : `#2F2B3D` plein, 12,3:1. Les titres réels sont à `0.9`. | `resources/styles/@core/base/libs/vuetify/_overrides.scss:30-35` (body, .text-body-1/2 → `medium-emphasis-opacity`) ; `resources/styles/@core/base/libs/vuetify/_variables.scss:21` (`$card-color` medium) ; `resources/js/plugins/vuetify/theme.js:87-88` (0,9 / 0,7) | **Très fort.** C'est la première chose que l'œil lit comme « mou ». |
| 2 | **Pas de hiérarchie typographique stable.** Le texte visible de `/home` emploie 16 couples taille/graisse, dont des graisses sans fichier (650 ; 550 dans `_identity.scss`) et des tailles fractionnaires (`clamp()` en vw). Le corps est à 15 px partout, avec 13 px gris en complément. | `/home` à 1440 : 13/400 ×45, 15/400 ×29, 13/500 ×26, 15/500 ×26, 18/500, 30/600, **30/650**, 34/700, 48/700, 48/400… `/company/modules` : **31,68 px**/700. Maquette : 14/22 corps, 20/600 sections, 34/600 titre, 38/600 chiffres. | `resources/styles/@core/template/libs/vuetify/overrides.scss:8` (`body{font-size:15px !important}`) ; `…/libs/vuetify/_variables.scss:8-9` (body-1 0,9375rem) ; `resources/js/components/app/AppPageHero.vue:112` (`clamp(2rem, 3.6vw, 3rem)`) ; `resources/js/components/app/LzSection.vue:39`, `AppStatStrip.vue:107`, `pages/company/modules/index.vue:2272` (`font-weight: 650`) | Fort : aucun niveau ne « tient », tout semble de la même importance. |
| 3 | **Surfaces sans séparation.** Le canevas #F8F7FA, les cartes blanches et une ombre à 4 % sans filet donnent un rapport panneau/canevas de 1,07:1. Les blocs flottent. La maquette, elle, s'appuie sur un rail ou un bandeau d'encre et un filet de 1 px. | ombre `.v-card` : `0 1px 2px rgba(16,24,40,.04)`, sans filet. Contraste panneau/canevas : 1,07. | `resources/styles/leezr/_identity.scss:17` (`--lz-shadow-card`) ; `resources/js/plugins/vuetify/theme.js:49` (background) | Fort, surtout sur les écrans larges. |
| 4 | **Composition non ancrée sur les grands écrans.** Le contenu est en `boxed` (max 1440) et centré dans la zone, alors que la navigation de 260 px reste collée à gauche. À 2560, le contenu est isolé au milieu, avec environ 430 px vides de part et d'autre. À 1920, il reste environ 110 px vides de chaque côté. La barre haute est une carte flottante de 54 px, distincte de la nav. | `.layout-page-content` : `max-width 1440`, `x=690` à 2560 ; `navbar-content-container` : 54 px de haut, rayon 6 px, blanc à 88 % | `resources/js/@layouts/styles/_variables.scss:20` (`$layout-boxed-content-width: 1440px`) ; `_placeholders.scss:12` ; réglage `content_width: 'boxed'` (`ThemePayload::defaults`) | Fort à 1920 et 2560 (« pas full-HD »). |
| 5 | **Barre haute translucide et floutée.** Le contenu qui défile sous la barre est flouté par `backdrop-filter: blur(6px)` (10 px dans une autre variante). Les captures et la lecture passent par une couche semi-transparente. Sept icônes d'action se disputent l'attention. | `backdrop-filter: blur(6px)` mesuré sur `.navbar-content-container`. Fond `rgba(255,255,255,.88)`. 7 boutons-icônes. | `resources/styles/@core/base/placeholders/_misc.scss:3-4` ; `…/_default-layout-vertical-nav.scss:25-26` ; réglage `navbar_blur: true` | Moyen. C'est le seul vrai « flou » présent, et il est volontaire. |
| 6 | **Bruit décoratif dans le hero.** Le hero combine un dégradé de marque, un halo radial et une ombre colorée de 40 px. Le prénom est en **Georgia italique** (police système, hors charte) à côté de Poppins 700 à −0,035 em. Le mélange de familles et le halo diluent la netteté perçue du bloc principal. | « Djamel » : Georgia italique 400, 48 px ; ombre `0 18px 40px -18px rgba(primary,.55)` | `resources/js/components/app/AppPageHero.vue:114` (Georgia), `:123-129` (dégradés + ombre), `:111` (animation `lz-rise`) | Moyen. |
| 7 | **Icônes multicolores sur pastilles teintées.** Chaque ligne « À traiter » a une icône d'une couleur différente sur une pastille teintée. Le bandeau d'information est en teinte sarcelle. Les chips mélangent beaucoup de teintes. La maquette garde des icônes à la couleur du texte et une seule teinte rare. | 9 lignes, 6 teintes distinctes | `components/dashboard/HomePrioritiesSection.vue` ; règle MF-6 « quiet chrome » non appliquée au cockpit | Moyen. |
| 8 | **Poppins n'a pas de chiffres tabulaires.** `font-variant-numeric: tabular-nums` est sans effet : à 40 px, « 1111 » mesure 51 px et « 0000 » 100 px. Les montants et compteurs ne s'alignent pas, et les colonnes « dansent » quand une valeur change. Inter les aligne (104/104 px). | mesure navigateur (`etude/typographie-*.png`) | mesuré sur `resources/fonts/poppins/*.ttf`. Le clone sert Poppins depuis Google (`GET /api/public/theme` → `active_source: google`) : même famille, non mesurée séparément (pas de réseau) | Moyen sur le cockpit et la finance, fort sur les tableaux. |
| 9 | **Chargement de police.** Sur le clone, la police vient de Google Fonts avec **9 graisses déclarées** (`application.blade.php:255-261`, `display=swap`). Il en résulte un affichage en police de repli puis un changement, une dépendance réseau et des déclarations « Public Sans » inutiles (fallback Vuexy `_variables.scss:3`). En local, Poppins est livrée en TTF (≈ 150 Ko par graisse). | `document.fonts` : Public Sans ×5 `unloaded`, Poppins 100–900 déclarées | `resources/views/application.blade.php:241-262` ; `resources/styles/@core/template/libs/vuetify/_variables.scss:3` | Faible sur la netteté, réel sur la stabilité (FOUT). |
| 10 | `will-change: transform, inline-size` sur la nav verticale, et `will-change: transform` sur des chevrons. La couche est composée à part. Sur macOS, Chrome n'utilise de toute façon pas l'anticrénelage sous-pixel ; aucun flou n'a été mesuré. | mesuré | `resources/js/@layouts/components/VerticalNav.vue:186` | Faible, à surveiller. |

## Écarts de mesure (1440 × 900, DPR 1)

| | Réel | Maquette |
|---|---|---|
| Nav | 260 px, blanche, 38 px par entrée | 264 px, sombre ou claire selon le réglage, 44 px par entrée |
| Barre haute | carte flottante de 54 px, floutée | 72 px, pleine largeur, opaque, filet |
| Contenu | `max-width` 1440, marge intérieure 24 px | `max-width` 1240, marge intérieure 40 px |
| Corps | 15 px / 22,5, à 70 % | 14 px / 22, encre pleine |
| Titre de page | aucun `h1` sur `/home` (hero 48 px 700 + Georgia) | 34 px / 42, 600 |
| Carte | rayon 12, ombre à 4 % | rayon 14, ombre e1 + filet 1 px |

## Plan correctif (sans code aujourd'hui, par ordre d'effet)

1. **Encre pleine pour le texte.**
   - `body`, `.text-body-*` et les cartes utilisent `--v-theme-on-surface` à opacité 1. Le texte secondaire passe par un jeton opaque `--muted` (dérivé dans `buildPalette`, contrôlé dans `paletteChecks`), plus jamais par une opacité.
   - Lieu : couche Leezr (`_identity.scss` / thème validé), sans toucher à `@core`.
   - Effet attendu : contraste du corps de 4,9 à 12,3:1.
2. **Échelle typographique unique** (`etude/echelle-typographique.png`) : 10 tailles, graisses 400, 500 et 600 seulement (700 pour le mot-symbole), aucune taille fractionnaire. On supprime les `clamp()` en vw des titres ainsi que les graisses 550 et 650.
3. **Surfaces.**
   - Canevas un cran plus soutenu (#F3F2F7, surcharge `background` existante).
   - Filet de 1 px sur tous les panneaux.
   - Ombre e1 en clair ; marches de surface en sombre.
4. **Composition grand écran.**
   - Contenu borné à 1240 et aligné sur la grille qui commence après la nav, au lieu d'être centré dans l'espace restant.
   - Barre haute pleine largeur et opaque, avec un filet au défilement.
   - `content_width` et `navbar_blur` restent des réglages. Seule leur valeur par défaut est à revoir, par le propriétaire.
5. **Cockpit apaisé.** Hero sans halo, sans ombre colorée et sans Georgia. Icônes à la couleur du texte. Une seule teinte de marque par écran (règle MF-6 déjà validée).
6. **Police avec chiffres tabulaires.**
   - Recommandation de l'étude : **Inter** pour l'interface (tnum, variable 100–900 ; latin + latin-ext ≈ 133 Ko pour toutes les graisses, contre environ 600 Ko de TTF Poppins).
   - Poppins reste celle du mot-symbole « leezr. ».
   - Inter est servie **en local** (woff2 auto-hébergé, poids limités) via le réglage Typographie existant (`active_source: local`, `PlatformFontFamily`). Il n'y a ni Google Fonts ni Public Sans résiduelle.
   - Décision du propriétaire et de ChatGPT : voir `DESIGN-SYSTEM.md` §6.
7. **À ne pas faire** : aucun `zoom` CSS, aucune `transform: scale` globale, aucun `filter` de « netteté ». Ils dégraderaient le rendu ou l'accessibilité (zoom navigateur, focus).

## Critère de réception permanent

Voir `README.md` § « Critère de réception permanent ». Une CI verte ne valide pas la fidélité visuelle.
