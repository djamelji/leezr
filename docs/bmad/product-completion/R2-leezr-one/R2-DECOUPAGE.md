# R2 — LEEZR ONE : découpage d'implémentation (préparation seulement)

Statut : **préparé, non autorisé**. Aucune implémentation R2 avant le GO de ChatGPT et du propriétaire.
R0 reste prioritaire.

Décisions reçues (ChatGPT, réception R2 rév. 2, 16/12/2026) :
- Inter pour l'interface, Poppins pour le logo uniquement ; chiffres tabulaires pour les données ;
- échelle typographique de la planche `etude/echelle-typographique` comme base, non rigide ;
- fond clair de référence #F3F2F7, personnalisable ;
- référentiel `DESIGN-SYSTEM.md` accepté ;
- tous les réglages Platform conservés ; navbar blur désactivé et largeur fluide recommandés par défaut, sans jamais écraser un choix déjà enregistré ;
- aucune police téléchargée en plus.

Contrainte transverse à chaque lot : capture de référence contre capture navigateur aux mêmes dimensions (390, 1024, 1280, 1440, 1920, 2560 ; DPR 1 et 2), clair et sombre, chaque mode de navigation, contrôle Design Guardian, puis iPhone du propriétaire. Une CI verte ne suffit pas.

## R2.1 — Socle typographique et colorimétrique
- **Police** : Platform gouverne déjà la typographie (`_SettingsTypography.vue`, `TypographyResolverService`, `useApplyTypography.js`, via la variable `--lzr-font-family` et des `@font-face` locaux). Inter entre comme **famille locale** gérée par ce réglage existant : fichier woff2 OFL, auto-hébergé, sous-ensembles latin et latin-ext, `font-display: swap`, préchargement. Elle devient la valeur par défaut seulement si aucune famille n'est déjà choisie. Pas de Google Fonts, pas de police codée en dur.
  - Logo : Poppins, isolé dans le composant du logo, jamais remplacé par Inter.
  - `font-variant-numeric: tabular-nums` sur les montants, les heures et les indicateurs (AppKpiTile, AppStatStrip, AppMoneyField, tableaux).
  - Le fichier Inter doit entrer dans le dépôt : provenance (release officielle rsms/inter, OFL), poids et empreinte à faire valider avant import (règle « aucune installation non autorisée »).
- **Échelle** : jetons `--lz-type-*` (taille, graisse, interligne) dans la configuration typographique Vuetify et `_variables.scss`. Suppression de la graisse 650 et de 31,68 px. Les tailles sont en rem, pour respecter le zoom utilisateur.
- **Couleur du texte** : encre pleine au lieu de l'opacité à 70 % (`_overrides.scss:30-35`, `theme.js:87-88`). Le texte secondaire devient un jeton (#696772 / #AFAEC5), contrôlé dans `paletteChecks`.
- **Jetons** : `buildPalette` reçoit inset, line, muted, brand-tint et identité de module, avec la justification de `DESIGN-SYSTEM.md`. Leur miroir PHP va dans `ThemePalettePolicy`, avec des tests JS et PHP.
- **Canevas** : #F3F2F7 comme valeur par défaut du `background` clair. Les overrides enregistrés sont conservés.
- **Surfaces** : filet d'1 px, jeton `line`, à la place de l'ombre à 0,04 (`_identity.scss:17`).
- Dépendances : aucune de R1, R3 ou R6. Il touche `palette.js`, déjà couvert par `theme-palette.test.mjs` et `Mf6ThemePalettesTest`.

## R2.2 — Coquille applicative : navigation et topbar
- La nav suit les réglages existants : semi-dark, réduite, horizontale, skin bordée. Sa couleur vient de la surface du thème configuré.
- Topbar : recherche globale, notifications, compte, contexte de société. `navbar_blur` est désactivé par défaut seulement si rien n'est enregistré.
- `content_width` fluide par défaut pour les espaces opérationnels ; la largeur encadrée reste disponible (`@layouts _variables.scss:20`).
- Mobile : barre basse de 5 entrées et feuille « Plus », avec `env(safe-area-inset-*)`.
- Composants : layouts `@layouts`, et la navigation générée par les manifestes de modules (ADR-986, entrée « Modules »).
- Dépendances : ADR-986, navigation par modules.

## R2.3 — Accueil Company
- La composition de `accueil-*` est alimentée **uniquement** par les sources de `CONTRATS-ACCUEIL.md`, sans aucune valeur codée en dur.
- Indicateurs fournis par les modules actifs, priorités filtrées par permission, « En direct » seulement si Reverb ou Echo est connecté (`LiveIndicator`). Chronologie selon le JobDomain. L'emplacement commercial n'apparaît que si une offre pertinente existe.
- Retrait de `AppPageHero` : Georgia italique, halo et lueur. Il est remplacé par un en-tête sobre.
- Composants : AppKpiTile, AppStatStrip, AppLivePanel, AppEmptyState, AppStatusText, LzSection.
- Dépendances : **R3** pour l'emplacement de capacité (42/45 impossible tant que seul Starter a une limite), **R6** pour les recommandations intelligentes. Sans eux, ces emplacements restent masqués.

## R2.4 — Catalogue et Mes modules
- Catalogue : recherche, domaines, tri, pagination « Afficher plus », sections « En préparation » et intégrations futures, sans logo tiers ni prix inventé. Prix canoniques uniquement.
- Mes modules : trois dimensions (disponibilité commerciale, activation, état opérationnel), compteurs dérivés.
- Un module non qualifié n'a jamais d'action d'achat. **Prérequis** : statut commercial de Discipline, aujourd'hui « available » par défaut.
- Dépendances : **R3** (statut commercial, cohérence consultation, devis et dépense, permission `billing.manage`), ADR-987.

## R2.5 — Parcours d'inscription
- L'identité LEEZR ONE s'applique au parcours réel, à fonctionnalités constantes : métier choisi par l'utilisateur, SIRET en aide, convention confirmée, étapes du code.
- Dépendances : **R1** pour les CGU et le consentement, absents aujourd'hui ; **R3** pour l'offre choisie à l'inscription.

## R2.6 — Qualification des premiers écrans signature
- Écrans : Accueil, Catalogue, Mes modules, Inscription. Captures réelles contre maquettes à toutes les tailles, en clair et en sombre, dans chaque mode de navigation et avec une autre marque.
- Contrôles : axe, si son installation est autorisée ; scan de contraste ; zéro débordement ; iPhone réel ; Design Guardian indépendant.
- Aucune généralisation aux 243 surfaces avant cette réception.

## Ordre proposé
R2.1, puis R2.2, puis R2.3 et R2.4 en parallèle (fichiers distincts), puis R2.5 et enfin R2.6.
R2.1 et R2.2 sont transverses et réversibles par réglages : un lot par branche, chacun avec ses captures.
