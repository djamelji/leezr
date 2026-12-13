# 06 — Politique UI (LOI DU PROJET)

> Ce document est **non négociable**. Il définit les règles absolues de gestion de l'UI.

---

## Principe fondamental

**L'UI est un stock fini. Toute UI provient exclusivement de Vuexy.**

## Source

- Source unique : `resources/ui/presets/` et `resources/js/` (extrait de Vuexy Full v9.5.0)
- Inventaire : `docs/ui/inventory.md` (vue globale) + `resources/ui/presets/` (code)
- Presets extraits : `resources/ui/presets/`

## Règles

### Ce qui est AUTORISÉ
- Sélectionner un composant/page/layout depuis `resources/ui/presets/`
- Assembler plusieurs presets existants ensemble
- Configurer un preset via ses props/slots
- Composer une page à partir de presets

### Ce qui est INTERDIT
- Inventer un composant UI
- Créer un layout inédit
- Designer une nouvelle interaction
- Modifier `@core/`, `@layouts/`
- Modifier un preset extrait (le fork est interdit)
- Mélanger logique métier dans un preset

## Workflow d'extraction d'un preset

1. Identifier le besoin UI
2. Chercher dans `docs/ui/inventory.md` et `resources/ui/presets/`
3. Localiser le composant dans `resources/ui/presets/{catégorie}/`
4. Renommer si nécessaire (suffixe `.preset.vue` optionnel)
5. Documenter dans `docs/ui/presets/{catégorie}.md`
6. Le preset est maintenant disponible pour le métier

## Si un composant UI manque

1. Vérifier qu'il n'existe pas sous un autre nom dans l'inventaire
2. Vérifier si un assemblage de presets existants peut couvrir le besoin
3. Si réellement manquant :
   - Consigner ci-dessous dans le registre des manques
   - Proposer une solution d'assemblage
   - Ne JAMAIS inventer

## Registre des manques UI

| Date | Besoin | Existe dans Vuexy ? | Solution proposée | Statut |
|------|--------|---------------------|-------------------|--------|
| 2026-02-11 | Page profil entreprise (mini-site company) | Non — `front/` = landing page SaaS uniquement | À définir après ADR-015 (choix rendering) | En attente |
| 2026-02-11 | Catalogue de services | Non | À définir après ADR-015 | En attente |
| 2026-02-11 | Page contact avec formulaire personnalisé | Partiel — `front/contact-us` = formulaire SaaS | À définir après ADR-015 | En attente |
| 2026-02-11 | Galerie / portfolio | Non | À définir après ADR-015 | En attente |
| 2026-02-11 | Carte et localisation | Non | À définir après ADR-015 | En attente |
| 2026-02-11 | Section horaires / disponibilités | Non | À définir après ADR-015 | En attente |

> **Note (2026-02-11)** : Les presets `front/` (11 fichiers) couvrent la landing page Leezr.com, pas les mini-sites company. La question est plus fondamentale que des manques ponctuels : si ADR-015 tranche en faveur de Laravel Blade, les mini-sites company n'utiliseront pas de presets Vue du tout. Ce registre sera réévalué après ADR-015.

## Structure des presets

```
resources/ui/presets/
├── atoms/        # Inputs, boutons, indicateurs (AppTextField, IconBtn...)
├── molecules/    # Groupes composés (TablePagination, AppStepper, TiptapEditor...)
├── organisms/    # Sections complexes (Notifications, TheCustomizer...)
├── dialogs/      # Modals (ConfirmDialog, UserInfoEditDialog...)
├── tables/       # Patterns tables CRUD
├── forms/        # Patterns formulaires
├── cards/        # Presets cards (stats, advanced, widgets)
├── dashboards/   # Widgets dashboard standalone
├── layouts/      # Composants layout (Navbar, Footer, Sidebar)
├── auth/         # Pages/composants authentification
├── pages/        # Presets pages complètes
├── charts/       # Composants graphiques
├── apps/         # Views spécifiques apps (ecommerce, invoice, user...)
├── navigation/   # Composants navigation
├── wizards/      # Patterns wizard multi-step
└── front/        # Sections front/marketing
```

## Convention de nommage

- Nom descriptif du rôle UI : `UserCrudTable.vue`, `ConfirmDeleteDialog.vue`
- Pas de préfixe métier dans un preset (ex: pas de `LeezrUserTable.vue`)
- Le nom décrit la fonction UI, pas le contexte métier

---

## ADR-782 (UX6) — Conventions visuelles Leezr

**Décision** : la loi « UI = stock fini Vuexy » reste valable pour les **primitives** (VBtn, VTextField, VTabs, VDataTable…). Au-dessus, Leezr dispose d'un petit socle de **composants applicatifs de composition** (`resources/js/components/app/`), construits uniquement avec ces primitives et les variables du thème (`--v-theme-*`, `--v-border-color`, opacités d'emphase). Ce n'est pas une seconde bibliothèque : aucun widget nouveau, aucune modification de `@core` ni de `@layouts`, mêmes thèmes clair et sombre.

| Besoin | Convention |
|---|---|
| En-tête de page | `AppPageHeader` : titre 24 px semi-gras, une phrase de contexte, actions à droite ; sur mobile, actions pleine largeur |
| Liste de réglages | `AppSettingsGroup` (titre + phrase + une surface) et `AppSettingRow` (icône discrète, nom, description, état, chevron ; ligne entière cliquable) |
| État | `AppStatusText` : pastille + texte, pas de puce colorée en série |
| Formulaire | `AppSurface` + `AppFormSection` : intitulé et explication à gauche, champs à droite ; empilés sous 960 px ; sections séparées par un filet |
| Onglets | soulignés (`VTabs class="border-b"`) ; plus de pilules ; aucun onglet quand il n'y en a qu'un |
| État vide | texte `text-body-2 text-medium-emphasis`, pas d'alerte colorée |
| Alerte | réservée à ce qui demande une action ou bloque |
| VCard | seulement quand la carte a un sens propre (indicateur, objet manipulable) ; jamais une carte par réglage ou par groupe de champs |
| Filtres | ligne alignée à gauche, largeurs bornées |
| Libellés | jamais de code brut (`FR`, `logistique`, `completed`) ni de jargon (« shift ») à l'écran |

## ADR-839 — `AppAccessState` (état « vous ne pouvez pas utiliser ceci ici »)

`resources/js/components/app/AppAccessState.vue` — **composition** de primitives Vuetify existantes (VCard, VAvatar, VIcon, VChip, VBtn), identique dans sa forme à l'ancienne carte `/company/403` ; aucun composant inventé, aucun preset modifié. Utilisé pour : permission manquante (Company `/company/403`, Platform `/platform/403`, onglet réservé, fiche refusée) et module indisponible (`/company/module-unavailable` : non activé, hors offre, option, non disponible). Règles : jamais de donnée de la ressource refusée, jamais une clé de permission comme explication, seules les actions que l'utilisateur peut réellement faire, retour à la page précédente toujours proposé.


## ADR-967.5 — Device Manager (DM-3) : dialogues et Modern Web Guidance

Modern Web Guidance (guide `dialog`) recommande l'élément natif `<dialog>` avec `showModal()`. La loi UI du projet impose le stock Vuexy : les dialogues d'action de la fiche appareil (suspendre, transférer, révoquer) utilisent donc `VDialog` et `DialogCloseBtn` (preset `dialogs/UserInfoEditDialog.vue`), qui gèrent déjà le focus, la touche Échap et le fond. **Aucun composant inventé.** Les autres recommandations s'appliquent telles quelles, car elles ne demandent aucun composant nouveau :
- le code à usage unique dans un seul champ (`type=text`, `inputmode=numeric`, `autocomplete=one-time-code`, consigne visible au-dessus, liée par `aria-describedby`) ;
- les états annoncés par `role=status` et `aria-live` ;
- les erreurs annoncées par `role=alert`.

Le QR code du shell `/display` réutilise le composant existant `core/components/AppQrCode.vue`.

## ADR-967.9 — Live Cockpit (LC-1.3) : sections d'un espace unique et Modern Web Guidance

- **Navigation entre les sections** (Vue d'ensemble, Appareils, Indicateurs) : `VTabs class="v-tabs-pill"` avec des liens de routeur (`LiveCockpitNav.vue`), comme les autres hubs Platform (Paramètres, Facturation, Mon compte, Communications). La règle d'ADR-782 (« onglets soulignés ») n'est pas appliquée ici : les hubs Platform l'ont tous remplacée par les pilules, et l'espace suit la convention Platform en vigueur. Aucun composant inventé.
- **Modern Web Guidance** (guides `navbar` et `tabs`) : une navigation entre pages n'est **pas** un widget ARIA d'onglets.
  - Le composant Vuetify garde ses rôles internes : ce sont des liens de routeur.
  - Il est enveloppé dans un `<nav>` libellé (« Sections du Live Cockpit »).
  - La section courante porte `aria-current="page"`.
  - Remplacer `VTabs` par une barre de navigation maison serait inventer un composant ; l'écart est consigné ici.
- **Vue d'ensemble** : `AppPageHeader`, `AppStatStrip`, `VCard` + `VList` (cartes du preset `apps/user/view`), `AppStatusText`. Chaque bloc n'apparaît qu'avec sa permission propre.
- **Fiche d'appareil** :
  - L'aperçu réutilise la vraie vue de l'écran (`LiveCockpitDisplay.vue`, découverte par `deviceDisplays`).
  - La mention « ce n'est pas une retransmission » est écrite en entier dans le corps de la carte : le sous-titre d'une `VCard` est tronqué sur mobile.
  - L'état de configuration (demandée ou confirmée) passe par `AppStatusText`.

## ADR-967.10 — Live Cockpit (LC-3) : Platform Command Center immersif

- **Écran distinct de l'administration Vuexy** (décision du propriétaire, relayée par ChatGPT) : affichage mural sombre, plein écran. Aucun preset de tableau de bord Vuexy ne couvre ce cas, celui d'un écran lu à distance. **Aucun composant n'est inventé** ; l'écran est un **assemblage** de primitives Vuetify et de la mise en forme partagée :
  - `VThemeProvider theme="dark"` (thème du projet) ;
  - `VChip` pour l'état LIVE et les faits ;
  - `VBtn` pour les vues ;
  - `VProgressLinear` pour la rotation ;
  - `VAlert` pour les états vide, indisponible ou périmé ;
  - `VIcon` (Tabler) ;
  - `useCockpitFormat` pour les valeurs, montants et dates.
  - Les tuiles sont des `article` en grille CSS ; leur typographie est fluide (`clamp`), pour être lisible du téléphone à l'écran TV.
- **Honnêteté de l'état** : « LIVE » n'apparaît que si le WebSocket est connecté **et** l'abonnement autorisé. Sinon : « Actualisation périodique » ou « Hors ligne ».
- **Mouvement** :
  - compteurs animés par `requestAnimationFrame`, la valeur finale est toujours celle de l'API ;
  - entrée des vues, célébration et pulsation LIVE en CSS.
  - Avec `prefers-reduced-motion: reduce`, ni animation ni transition, et les valeurs s'affichent directement.
- **Modern Web Guidance consulté** :
  - `efficient-background-processing` : pas de lecture ni de rotation quand la page est masquée, rattrapage au retour ;
  - `motion` : animations sur le compositeur, mouvement réduit respecté ;
  - `detect-initial-visibility-state` : la reprise repose sur `visibilitychange`, aucune mesure de performance n'est faite ici.
- **Aperçu** dans la fiche d'appareil : même composant, encadré (`preview`), en lecture périodique, avec les droits de l'opérateur.
- **Capture officielle du propriétaire** : pas encore reçue. La mise en page suit le mandat (grands KPI, horloge, LIVE, cinq vues, rotation, faits) et sera alignée sur la capture dès sa réception, sans changer le contrat de données.
