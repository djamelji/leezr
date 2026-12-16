# Qualification de l'arabe : état réel et plan (préparation seule)

- **Nature** : audit en lecture seule. Rien n'est implémenté, aucune police n'est téléchargée, aucun paquet n'est installé.
- **Code lu** : `/Users/djamel/Sites/leezr`, branche `dev`, commit `7bfd2d2e`. Références `fichier:ligne` sur ce commit.
- **Mesures** : par un script Python de comparaison des clés aplaties des fichiers JSON (exécuté dans le bac à sable de session, non versionné), et par `node -e` (Node 20.20, ICU embarqué) pour le comportement d'`Intl`.

---

## 1. Synthèse

1. **L'arabe n'est pas une langue du produit aujourd'hui : il est à 4 %.**
   - `ar.json` couvre **744 des 18 143 clés** de `en.json`.
   - **330 des 392 espaces de noms** sont absents : Planning, Documents, Paie, Facturation société, Personnes, Inscription, Accueil…
   - Le reste s'affiche **en anglais** par repli (`fallbackLocale: 'en'`, `resources/js/plugins/i18n/index.js:14`).
   - Le choix est déjà masqué aux nouveaux comptes (`selectable: false`, `themeConfig.js:21-37` ; filtre `resources/js/layouts/components/NavbarGlobalWidgets.vue:43`).
2. **Le serveur ne connaît pas l'arabe** :
   - pas de `lang/ar/`, donc `X-Locale: ar` est ignoré (`app/Http/Middleware/ApplyRequestLocale.php:19-22`) ;
   - courriels limités à `['fr', 'en']` (`app/Core/Notifications/MailLocale.php:16`) ;
   - marché FR limité à `languages => ['fr', 'en']` (`app/Core/Markets/MarketRegistry.php:47`).
3. **La mécanique RTL est saine et le CSS est déjà presque entièrement logique** :
   - `VLocaleProvider :rtl` (`resources/js/App.vue:33`) ;
   - attribut `dir` posé à l'exécution (`resources/js/@core/initCore.js:24-30` → `resources/js/@layouts/utils.js:78-82`) ;
   - ≈ 0 propriété physique dans le CSS métier, contre ≈ 890 usages logiques dans `pages/`.

   Les vrais chantiers RTL sont ailleurs :
   - **icônes directionnelles** non retournées (≈ 160 occurrences ; `flip-in-rtl` dans 17 fichiers seulement) ;
   - **frises horaires** (sens du temps) ;
   - quelques `translateX` et `scrollLeft` ;
   - **graphiques** ;
   - **PDF** (dompdf ne met pas en forme l'arabe).
4. **Typographie** : Inter n'a aucun glyphe arabe. Il faut une famille arabe OFL **en complément** (pile par `unicode-range`), choisie sur planche. Le réglage Typographie actuel ne gère qu'**une** famille active (`app/Core/Typography/TypographyResolverService.php:25-64`).
5. **Formats** : `Intl` est déjà centralisé (`resources/js/utils/datetime.js:9-20`, `resources/js/utils/money.js:13-21`). Il faut pourtant figer explicitement le **calendrier grégorien** et les **chiffres occidentaux** (`-u-ca-gregory-nu-latn`) : le résultat dépend de la version ICU et de la région (voir §5). On compte aussi **24 appels `Intl` avec une locale codée en dur** (par exemple `AppKpiTile.vue:64-74` en `fr-FR`).
6. **Effort réaliste** pour une vraie expérience arabe :
   - ≈ 73 000 mots d'interface et ≈ 22 000 mots côté serveur à traduire **et relire par un arabophone** ;
   - 4 à 6 semaines d'ingénierie RTL, formats, typographie et PDF, hors traduction.

   Ce n'est pas un lot de polish. Proposition : statut « non commercialisé » jusqu'à la qualification complète (§7).

---

## 2. Couverture des traductions

### 2.1 SPA : `resources/js/plugins/i18n/locales/*.json`

| Mesure | Valeur |
|---|---|
| Clés (feuilles) ar / en / fr | **906** / 18 143 / 18 190 |
| Clés en absentes de ar | **17 399** (couverture **4,10 %**) |
| Clés ar absentes de en | 162 : restes du gabarit Vuexy (`UI Elements`, `Forms & Tables`, `Charts & Maps`, `Kanban`…), sans usage produit |
| Valeurs ar sans aucun caractère arabe | **85**, dont 8 nombres (`"2"`, `"10"`…), `Stripe`, et **77 valeurs identiques à l'anglais**, par exemple tout `companyStorage.*` (« Included storage », « {percent}% used », « You are approaching the storage included… ») |
| Espaces de noms entièrement absents | **330 / 392** : `planning` (599 clés), `liveCockpit` (409), `documents` (399), `companyBilling` (386), `people` (325), `discipline` (297), `email` (236), `devices` (230), `landing` (212), `register` (208)… |
| Espaces partiels | `platformBilling` 83/796, `permissionCatalog` 168/330, `audit` 27/278, `companyModules` 24/236, `nav` 16/150, `notifications` 10/154, `payroll` 3/207 |
| Clés au pluriel (`a \| b`) | 90 en anglais, **0** en arabe. L'arabe a **6 catégories** CLDR (zero, one, two, few, many, other). Aucune `pluralRules` n'est déclarée pour `ar` (`resources/js/plugins/i18n/index.js:10-16`) |
| Paramètres `{x}` incohérents ar / en | 0 |
| **Clés brutes à l'écran** | Aucune détectée statiquement pour ar. Les 45 clés présentes **seulement en fr** sont soit des « textes-clés » (`catalogTexts.<texte anglais>`, 23 : le texte anglais s'affiche), soit protégées par `te()` (`notificationTopics.workforce_*`, `resources/js/pages/platform/settings/_SettingsNotifications.vue:11`), soit des mots-clés de recherche (`globalSearch.keywords.*`). Le test `Adr912I18nInvariantTest::test_no_raw_i18n_key_in_components_and_pages` (`tests/Feature/Adr912I18nInvariantTest.php:37`) garde les clés brutes, **pas la complétude par langue** |
| Volume à traduire | 18 018 chaînes anglaises, **≈ 72 800 mots** |

**Conséquence** : un utilisateur arabe voit aujourd'hui une interface **en miroir (RTL) mais en anglais à 96 %**. C'est exactement l'« interface anglaise retournée » à éviter.

### 2.2 Serveur : `lang/`

- `lang/en` (65 fichiers) et `lang/fr` (67 fichiers, dont `validation.php` et `dataExtract.php` absents de `en`). **Pas de `lang/ar`.** Volume : ≈ 22 300 mots dans `lang/en/*.php`.
- **Validation** : `lang/fr/validation.php` (79 lignes) ; l'anglais vient du cadre (`vendor/laravel/framework/src/Illuminate/Translation/lang/en`). Pour l'arabe, il faudrait un `lang/ar/validation.php` complet, sans paquet externe, rédigé et relu.
- **Langue des requêtes** : `ApplyRequestLocale` n'accepte qu'un dossier présent (`is_dir(lang_path($locale))`, `:20`). Sans `lang/ar`, tous les refus métier et toutes les erreurs de validation reviennent dans la langue par défaut (`config/app.php:81`, `APP_LOCALE` par défaut `en`).
- **Notifications et courriels** :
  - `MailLocale::SUPPORTED = ['fr', 'en']` (`:16`), repli marché puis `config('app.locale')` (`:40-46`) ;
  - le gabarit pose `lang` mais **pas `dir`** (`resources/views/emails/layout.blade.php:7`), avec une pile système sans police arabe explicite (`:13`) ;
  - `NotificationTopicInstallCheck` vérifie `['fr', 'en']` (`app/Core/Notifications/NotificationTopicInstallCheck.php:28`).
- **Factures** :
  - `InvoiceLineDescriptor` raisonne en « fr ou sinon anglais » (`app/Core/Billing/InvoiceLineDescriptor.php:15`) ;
  - le PDF de facture prend `lang` mais pas `dir` (`resources/views/billing/invoice-pdf.blade.php:2`).

  Une facture française reste légalement en français : il ne faut **pas** traduire les factures, seulement l'interface qui les présente.
- **PDF de documents** :
  - dompdf (`composer.json:10`, `barryvdh/laravel-dompdf`) et police DejaVu Sans (`app/Core/Documents/Services/DocumentPdfGenerator.php:84`) ;
  - dompdf **ne réalise pas la mise en forme contextuelle (liaison des lettres) ni l'algorithme bidi** : un texte arabe sortirait en lettres isolées et dans le mauvais ordre. Limite connue de la bibliothèque, à confirmer par un rendu d'essai ;
  - `tecnickcom/tcpdf` est déjà dans `composer.json:22` et gère l'arabe et le RTL : c'est une piste pour les seuls documents en arabe ;
  - **attention** : les documents légaux français (contrats, attestations, DSN, DPAE) restent en français et en caractères latins.
- **Traductions administrées** : `TranslationMatrixService` / `translation_bundles` (`app/Core/Markets/TranslationMatrixService.php:20-23`, routes `routes/platform.php:588-590`) permettent de gérer les traductions en base. C'est l'outil de relecture naturel, à condition d'y ouvrir `ar`.

### 2.3 Démarrage de l'application

- `resources/views/application.blade.php:13` : `<html lang="en">` statique, **sans `dir`**. La direction n'est posée qu'après le démarrage de Vue (`initCore.js:24-30`), d'où un **flash LTR** au premier rendu en arabe.
- Le magasin de mise en page démarre `isAppRTL = ref(false)` (`resources/js/@layouts/stores/config.js:91-92`) avant d'être corrigé par la langue.

---

## 3. Préparation RTL

### 3.1 Moteur

- **Vuetify** :
  - `VLocaleProvider :rtl="configStore.isAppRTL"` (`resources/js/App.vue:33`) ;
  - adaptateur vue-i18n (`resources/js/plugins/vuetify/index.js:70-72`) ;
  - les composants Vuetify gèrent eux-mêmes leur RTL.
- **Langues** : `langConfig` avec `isRTL: true` pour `ar` (`themeConfig.js:33-37`) ; `initCore` aligne `isAppRTL` sur la langue (`resources/js/@core/initCore.js:24-30`).
- **Gabarit Vuexy** : 20 règles `rtl` dans `resources/styles/@core` (nav verticale et horizontale, champs, dialogues, panneaux, ApexCharts `apex-chart.scss:69,96`).
- **Customizer** : bascule `dir` manuelle (`resources/js/@core/components/TheCustomizer.vue:175-206`). À ne pas exposer, la direction doit suivre la langue.

### 3.2 Propriétés CSS physiques

Comptage dans les blocs `<style>`, `.scss` et `.css`. Motifs recherchés : `margin|padding-left|right:`, `left:|right:`, `text-align:left|right`, `border-left|right`, `float`, coins physiques, `translateX(`.

| Zone | Décl. physiques | dont `translateX` | Usages logiques |
|---|---|---|---|
| `resources/styles/leezr` | **0** | 0 | 5 |
| `resources/styles/@core` | 15 | 15 | 49 |
| `resources/js/pages` | 15 (8 fichiers) | 11 | **≈ 888** |
| `resources/js/components` | 6 (4 fichiers) | 2 | 55 |
| `resources/js/modules` (Live Cockpit) | 12 (3 fichiers) | 1 | 7 |
| `resources/js/layouts` | 2 | 2 | 24 |
| `resources/js/@core` + `@layouts` | 6 | 4 | 23 |

Les usages logiques sont les classes `ms-`/`me-`/`ps-`/`pe-`, `text-start`/`text-end`, `margin|padding|inset-inline-*` et `text-align: start|end`. La discipline logique est déjà la règle.

**Exemples à corriger** :

| Fichier:ligne | Constat |
|---|---|
| `resources/js/pages/maintenance.vue:231,296,325,350` | `margin-left`, `right: 0`, `padding-left: 20%` |
| `resources/js/components/MaintenancePreview.vue:171,281,306` | idem (aperçu de maintenance) |
| `resources/js/components/dashboard/DashboardGrid.vue:513` | `right: 4px` |
| `resources/js/@core/components/app-form-elements/AppDateTimePicker.vue:520-521` | `right: 3.65rem; left: unset` (gabarit) |
| `resources/js/pages/company/billing/_BillingNextInvoice.vue:38` | classe `text-right` (seule classe utilitaire physique trouvée dans un gabarit) |
| `resources/js/pages/platform/email/_EmailView.vue:73` | citation inline `border-left` / `padding-left` dans le HTML d'un courriel |
| `resources/js/pages/company/workforce/planning/_TouchMoves.vue:16` | fantôme de glisser-déposer `left: x px` (coordonnées écran : juste en RTL, à vérifier) |
| `resources/js/pages/company/workforce/planning/index.vue:1398-1406` | défilement automatique `scrollLeft += 18` près du bord droit. **En RTL, `scrollLeft` est négatif ou inversé** : le sens s'inverse |
| `resources/js/pages/company/workforce/planning/_DayTimeline.vue:225-227` | graduations centrées par `translateX(-50%)` / `-100%` alors que la position est logique (`insetInlineStart`, `:134,183,191,207`) : **décalées d'une demi-largeur en RTL** |
| `resources/js/layouts/components/NotificationToast.vue:187-191` | toast entrant par `translateX(100%)` (arrive du mauvais côté) |
| `resources/js/modules/platform-admin/live-cockpit/commandCenter.css:48-49` | `padding-left/right` avec zones sûres (Platform, écran TV : hors périmètre arabe) |

### 3.3 Icônes à retourner

Occurrences Tabler dans `pages/`, `components/`, `layouts/`, `modules/` et `core/` :

| Icône | Occurrences |
|---|---|
| `tabler-chevron-right` | 62 |
| `tabler-arrow-right` | 49 |
| `tabler-send` | 42 |
| `tabler-arrow-left` | 28 |
| `tabler-arrow-back-up` | 10 |
| `tabler-chevron-left` | 9 |
| `tabler-external-link` | 7 |
| `tabler-logout` / `login` | 3 / 2 |
| `tabler-corner-down-right` | 2 |

- La classe `flip-in-rtl` existe (`resources/styles/@core/base/_utilities.scss:111`) mais ne sert que dans **17 fichiers**, presque tous hérités du gabarit (connexion, réinitialisation, `AppStepper`, recherche). Elle n'apparaît dans **aucun** écran métier Company (par exemple `pages/company/settings/index.vue:272,310` : chevrons non retournés).
- **Règle à poser** :
  - retourner ce qui exprime une **direction de parcours** : suivant/précédent, retour, chevrons de liste, envoi ;
  - **ne pas** retourner ce qui représente un objet réel : lecture média, horloge, coche, graphiques, logos, `external-link`.
  - Ce doit être un composant ou une directive unique, pas une classe posée à la main 160 fois.

### 3.4 Graphiques

- **Bibliothèques** : ApexCharts 3.54.1 et Chart.js 4.5.1 (`package.json:43-44,64`). Composants : `resources/js/core/components/LzrApexChart.vue`, `LzrGauge.vue`, widgets `views/company-dashboard/*` et `views/platform-dashboard/*`.
- **Principe** : un axe temporel reste **de gauche à droite** même en arabe. C'est la convention de la plupart des produits arabes pour les séries chiffrées ; le graphique ne se retourne pas en miroir. On s'assure en revanche que :
  - légendes, infobulles et titres sont en RTL ;
  - les nombres sont isolés (`<bdi>` / `unicode-bidi: isolate`) ;
  - les marges internes physiques (`padding: { left, right }`, par exemple `components/design-lab/LabTrendDemo.vue:31`) ne coupent pas les libellés arabes.
- **Planning et frise du jour** : la position logique (`insetInlineStart`) fait déjà **défiler le temps de droite à gauche** en RTL. C'est une **décision produit** à trancher sur planche avec un arabophone : soit le temps reste de gauche à droite comme dans les graphiques (cohérence des chiffres), soit il suit le sens de lecture. Dans le premier cas, la frise doit forcer `direction: ltr` localement.

---

## 4. Typographie

- **Constat** : Inter (police d'interface recommandée, `../DESIGN-SYSTEM.md` §4) et Poppins (mot-symbole, `resources/fonts/poppins`) **n'ont aucun glyphe arabe**. Sans police arabe déclarée, le navigateur prend la police système : Geeza Pro sur iOS et macOS, Noto Naskh ou Noto Sans Arabic sur Android, Segoe UI sur Windows. Le rendu est alors **différent sur chaque appareil**, sans maîtrise des graisses ni des métriques.
- **Moteur actuel** : une famille active (locale ou Google), plus éventuellement des familles titres et corps (`TypographyResolverService.php:25-30,41-64`). Il **n'existe pas de pile par écriture**. Il faudra soit une famille « complément arabe » déclarée avec `unicode-range: U+0600-06FF, U+0750-077F, U+08A0-08FF, U+FB50-FDFF, U+FE70-FEFF`, soit une pile `font-family: Inter, <Arabe>, system-ui`.

### 4.1 Familles candidates (SIL OFL 1.1 : licence à reconfirmer sur la source au moment du téléchargement, qui reste soumis à l'accord du propriétaire)

| Famille | Style | Graisses | Variable | Harmonie avec Inter | Chiffres | Remarques |
|---|---|---|---|---|---|---|
| **IBM Plex Sans Arabic** | Grotesque, contraste faible, formes ouvertes | 7 (Thin→Bold, dont Text) | Non (statiques) | Bonne : dessin rationnel, hauteur des dents proche d'une hauteur d'x moyenne ; dessinée comme compagne d'une linéale | Arabes et occidentaux ; tabulaires à vérifier | Très lisible de 12 à 14 px ; 3 fichiers (400/500/600) suffisent |
| **Noto Sans Arabic** | Linéale neutre (Naskh simplifié) | 100→900 | **Oui** (graisse et chasse) | Bonne : axe de graisse aligné sur Inter variable (400/500/600 identiques) | Arabes et occidentaux | Couverture très large (persan, ourdou) ; fichier plus lourd ; c'est souvent la police système Android, donc cohérence entre appareils |
| **Cairo** | Koufi moderne, géométrique | 200→1000 | Oui | Moyenne : plus géométrique, s'accorde mieux avec Poppins qu'avec Inter ; porte son propre latin (à ne pas utiliser) | Arabes et occidentaux | Très présente dans les SaaS arabes ; compacte, bonne en titres |
| **Readex Pro** | Linéale conçue pour la lisibilité (extension arabe de Lexend) | 160→700 | Oui | Moyenne à bonne ; chasse large | Arabes et occidentaux | Lisibilité, accessibilité |
| **Tajawal** | Géométrique, contraste faible | 7 (200→900) | Non | Moyenne | Arabes et occidentaux | Légère, populaire au Maghreb et au Moyen-Orient |
| **Almarai** | Linéale arrondie | 4 (300/400/700/800) | Non | Faible : pas de 500 ni de 600, donc l'échelle 400/500/600 du système de design est impossible | — | À écarter pour l'interface |

**Critères de choix, mesurés sur planche locale après téléchargement autorisé** :

1. graisses 400, 500 et 600 disponibles, alignées sur l'échelle (`DESIGN-SYSTEM.md` §4) ;
2. hauteur optique du corps arabe à 14 px équivalente à Inter à 14 px. Si besoin, réglage par `size-adjust` dans `@font-face`, sans toucher à Inter ;
3. **interligne** : l'arabe a des ascendantes et descendantes plus hautes (points, hamza, shadda). L'échelle 14/22 doit être vérifiée sans collision ; `ascent-override` et `descent-override` sont possibles ;
4. **chiffres tabulaires** effectifs (`font-variant-numeric: tabular-nums`) **dans la police qui rend les chiffres**. Si les chiffres restent occidentaux (§5), ils sont rendus par Inter grâce à `unicode-range` : c'est un argument pour la pile par plage ;
5. poids du fichier (sous-ensemble arabe), lisibilité 12-13 px sur l'iPhone réel du propriétaire, `ـ` (tatweel) et ligatures `لا` correctes ;
6. licence OFL et service **local** (réglage Typographie `active_source: local`), sans appel à Google en production.

**Proposition** : planche comparative **IBM Plex Sans Arabic / Noto Sans Arabic / Cairo** à côté d'Inter, sur trois écrans pilotes (Accueil, Planning, Catalogue). Décision ChatGPT, téléchargement soumis au propriétaire.

---

## 5. Formats localisés

### 5.1 Ce que fait le code

- **Dates** : `displayLocale()` combine la **langue de l'interface** et la **région du marché** (`resources/js/utils/datetime.js:9-20`). Une interface arabe sur le marché FR donne `ar-FR`. Toutes les dates passent par `formatDate` / `formatDateTime` (`:32-63`).
- **Monnaie** : `formatMoney()` utilise `world.locale`, la locale du **marché** et non la langue (`resources/js/utils/money.js:13-21`). En arabe, les montants resteraient donc au format `fr-FR` (« 1 234,50 € ») au milieu d'un texte arabe. C'est une incohérence avec les dates, à décider.
- **Locales codées en dur** : **24** appels `new Intl.*('fr…'|'en…')` / `toLocale*String('fr…')`, par exemple `resources/js/components/app/AppKpiTile.vue:64,65,67,74` (`fr-FR`), `datetime.js:114` (`en-CA`, usage technique, correct). On compte aussi **23** `toLocale*String()` sans argument, donc avec la langue du navigateur, et 20 littéraux `'fr-FR'` dans des `.vue`.
- **Sélecteur de date** : flatpickr avec `Arabic` déjà importé (`resources/js/components/app/AppDateField.vue:6-7`) et `firstDayOfWeek: 1` imposé (`resources/js/utils/dateFieldConfig.js:34`). Le lundi est correct pour la France.

### 5.2 Comportement mesuré d'`Intl` (Node 20.20, ICU embarqué)

| Locale | Date longue | 1 234,50 EUR | Calendrier | Chiffres |
|---|---|---|---|---|
| `ar-FR` | 16 ديسمبر 2026 | ‏1,234.50 € | gregory | latn |
| `ar` | 16 ديسمبر 2026 | ‏1,234.50 € | gregory | latn |
| `ar-MA` | 16 دجنبر 2026 | ‏1.234,50 € | gregory | latn |
| `ar-SA` | ١٦ ديسمبر ٢٠٢٦ | ‏١٬٢٣٤٫٥٠ € | gregory | **arab** |

Le système de chiffres et le calendrier par défaut **varient selon la région et la version de CLDR/ICU** (Safari iOS, Chrome et Node n'embarquent pas la même). Il ne faut donc **jamais compter sur le défaut**.

### 5.3 Décisions proposées

| Sujet | Proposition | Justification |
|---|---|---|
| Calendrier | **Grégorien imposé** (`-u-ca-gregory`), sans affichage hégirien en 1.0. L'hégire n'est envisageable qu'en mention secondaire facultative, plus tard | Toutes les dates du produit sont légales et françaises (contrat, paie, congés, DPAE). Une date hégirienne serait une source d'erreur |
| Chiffres | **Occidentaux** (`-u-nu-latn`) par défaut | Utilisateurs probables : salariés et gestionnaires arabophones en France, souvent maghrébins (le Maghreb utilise les chiffres occidentaux) ; identifiants (SIRET, NIR, IBAN, plaques) en chiffres latins ; alignement tabulaire avec Inter. Les chiffres arabes-indiens pourraient devenir une préférence utilisateur plus tard |
| Monnaie | Devise du **marché** (EUR), format de la **langue** + `nu-latn` (par exemple ‏1,234.50 € ou 1.234,50 € selon la région arabe retenue) ; **montant isolé** (`<bdi>`) | Cohérence avec les dates (`displayLocale`) ; le symbole € reste correctement ordonné grâce à l'isolation |
| Téléphone | Toujours affiché et saisi en **LTR isolé** (`dir="ltr"` sur `type="tel"`, `DynamicFormRenderer.vue:170,290`), format E.164 / national FR inchangé | Un numéro est une suite LTR, même dans une phrase arabe |
| Noms de personnes | Affichés **tels que saisis**, isolés (`<bdi>`), sans translittération ; ordre prénom/nom inchangé | Les noms viennent des dossiers RH français. Les exports réglementaires (DSN, DPAE) restent en caractères latins, à vérifier dans le cahier technique DSN avant d'accepter une saisie en écriture arabe |
| Données mixtes | Isoler systématiquement codes, e-mails, IBAN, SIRET, références et heures | Algorithme bidi : sans isolation, la ponctuation et les chiffres se déplacent |
| Pluriels | Déclarer des `pluralRules.ar` (6 catégories) dans `createI18n` et utiliser `Intl.PluralRules('ar')` | 90 clés au pluriel en anglais, 0 en arabe |

---

## 6. Écarts par rapport à une vraie expérience arabe (et non une interface anglaise retournée)

1. Texte : 96 % non traduit (SPA) et 100 % côté serveur (refus, validation, courriels).
2. Pluriels : aucune règle arabe.
3. Typographie : aucune police arabe maîtrisée.
4. Direction : flash LTR au démarrage ; icônes de parcours non retournées ; frises et graduations décalées ; toasts.
5. Formats : montants au format du marché ; chiffres et calendrier non figés ; 24 locales codées en dur.
6. Documents : PDF arabes impossibles avec dompdf (forme des lettres, bidi) ; courriels sans `dir`.
7. Contenu métier : libellés de JobDomain, de conventions, de modules (noms de manifestes en anglais, par exemple « Workforce Leave ») et de documents générés. Ces textes ne passent pas tous par i18n.
8. Gouvernance : `MailLocale`, `MarketRegistry.languages` et les contrôles d'installation des sujets de notification sont figés sur `['fr', 'en']`.

---

## 7. Plan de qualification

### Étapes

| Étape | Contenu | Effort indicatif | Critères d'acceptation |
|---|---|---|---|
| **Q0 : Décision de périmètre** | ChatGPT et propriétaire : qui sont les utilisateurs arabophones ? Espace collaborateur seulement, ou aussi gestion ? Quels marchés ? L'arabe reste `selectable: false` tant que Q6 n'est pas passée | 0,5 j | Décision écrite : périmètre d'écrans (recommandé : **espace collaborateur d'abord**, ≈ 10-15 % des clés), chiffres, calendrier, monnaie, sens de la frise |
| **Q1 : Socle technique RTL** | `<html lang dir>` posé côté serveur depuis la préférence (`application.blade.php:13`) ; `isAppRTL` initial juste ; composant d'icône directionnelle ; correction des ≈ 15 cas physiques et `translateX` du §3.2 ; défilement `scrollLeft` RTL ; règle Stylelint interdisant les propriétés physiques dans `resources/js` et `resources/styles/leezr` | 4-6 j | 0 propriété physique hors `@core`/Live Cockpit (Stylelint vert) ; 0 flash LTR (capture au premier rendu) ; icônes de parcours retournées, objets non retournés (liste de contrôle) |
| **Q2 : Formats** | `displayLocale()` + `-u-ca-gregory-nu-latn` imposés ; `formatMoney` aligné sur la langue (décision Q0) ; suppression des 24 locales codées en dur au profit des utilitaires ; isolation `<bdi>` des valeurs mixtes (composant `AppValue`) ; `pluralRules.ar` | 3-4 j | Tests unitaires `Intl` pour `ar-FR` (chiffres latins, grégorien, € isolé), identiques sous Safari iOS, Chrome et Node ; aucun `new Intl.*('fr` hors utilitaires (test d'invariant) |
| **Q3 : Typographie** | Planche des 3 candidates (§4.1) ; téléchargement **autorisé par le propriétaire** ; service local, pile par `unicode-range` ; extension du réglage Typographie (« complément par écriture ») | 3-5 j | Choix motivé (métriques, graisses 400/500/600, interligne sans collision, tabulaires) ; contraste ≥ 4,5:1 conservé ; netteté vérifiée sur l'iPhone réel |
| **Q4 : Traduction** | Traduction du périmètre Q0 par un traducteur **arabophone humain** (pas une traduction automatique non relue), glossaire RH et transport FR→AR, relecture dans la Translation Matrix (`ar` ajouté) ; `lang/ar/*.php` du même périmètre, dont `validation.php` ; `MailLocale` et `MarketRegistry` ouverts à `ar` | Périmètre collaborateur : ≈ 8-12 k mots, 2-3 semaines calendaires ; produit complet : ≈ 95 k mots, plusieurs mois | Couverture ≥ 100 % du périmètre (test de complétude **par langue et par espace de noms**, nouveau) ; 0 valeur ar identique à en ; 0 chaîne anglaise visible (scan DOM des écrans du périmètre) ; validation et refus serveur en arabe |
| **Q5 : Documents et courriels** | `dir` + police dans `emails/layout.blade.php` ; documents **non légaux** en arabe via TCPDF (déjà présent) **ou** maintien en français avec mention ; documents légaux FR jamais traduits | 3-5 j | Rendu PDF d'essai : lettres liées, ordre bidi juste ; courriel arabe lisible sur iOS Mail et Gmail |
| **Q6 : Recette** | Arabophone natif sur l'iPhone réel ; 3 écrans pilotes à 390 et 1440, clair et sombre ; parcours réel (pointage, demande d'absence, document) | 2-3 j | Aucun défaut bloquant ; liste de contrôle bidi (nombres, dates, noms, téléphones) ; décision ChatGPT pour repasser `selectable: true` |

### Ordre et dépendances

Q0 → (Q1 ∥ Q2 ∥ Q3) → Q4 → Q5 → Q6.

Q1 à Q3 profitent aussi au français (logique CSS, formats, typographie). On peut donc les livrer avant toute traduction. La traduction ne commence qu'avec la typographie validée, pour juger les longueurs réelles.

### Ce que ce plan exclut

- toute traduction automatique publiée sans relecture ;
- tout calendrier hégirien sur des données légales ;
- toute traduction des documents légaux français ;
- tout téléchargement ou installation sans accord du propriétaire.

## Addendum 16/12 — vérifications demandées par l'architecte

- **Couverture recomptée** : en.json 18 143 clés ; ar.json 906 clés, dont 744 présentes dans en.json et 162 orphelines (absentes de en.json). Couverture utile = 744 / 18 143 = **4,10 %**. Le calcul 906 / (906 + 17 399) ≈ 4,95 % compte à tort les 162 orphelines.
- **Exposition dans le sélecteur** : l'arabe est déjà retiré comme langue non qualifiée (ADR-912 U0) : `themeConfig.js` le déclare `selectable: false` ; `NavbarGlobalWidgets.vue:43` ne le liste que pour un compte qui l'avait déjà choisi (préférence et RTL conservés). Aucun nouveau choix possible. Exposition résiduelle : les seuls comptes ayant choisi l'arabe avant ADR-912.
- **Décision architecte** : préparation Q0–Q6 validée, chantier **non lancé** (terminer d'abord les langues qualifiées). Chiffres occidentaux et calendrier grégorien **non imposés universellement** : à définir par marché et par nature de donnée.
