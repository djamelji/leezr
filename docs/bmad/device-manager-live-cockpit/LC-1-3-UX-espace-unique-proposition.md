# LC-1.3 — Espace unique « Live Cockpit » : arborescence UX et parcours (PROPOSITION, à valider)

> Statut : **proposition soumise à ChatGPT, aucune ligne de code avant GO**. Demande du propriétaire (2026-12-12) : une seule entrée pour tout gérer (associer un appareil, choisir ce qu'il affiche, tout modifier à distance), sans deux menus « Appareils » et « Live Cockpit ».

## 1. Constat (état livré LC-1.2)

| Aujourd'hui | Où | Problème |
|---|---|---|
| Live Cockpit › Indicateurs | groupe Cockpit, `platform/live-cockpit/metrics` | entrée séparée |
| Appareils (parc, fiche, associer) | groupe Système, `platform/devices/*` | entrée séparée, sous un autre groupe |
| Contenu d'un écran | fiche appareil (LC-1.2) | bien placé, mais dans l'espace « Système » |

## 2. Arborescence cible (seules les sections fonctionnelles sont visibles)

```
Platform › Live Cockpit                    (une seule entrée de menu, groupe Cockpit)
├── Vue d'ensemble     /platform/live-cockpit/overview      [view_live_cockpit OU view_devices]
│     compteurs du parc (en ligne / instable / hors ligne / suspendus), écrans Live Cockpit,
│     alertes de disponibilité ouvertes, raccourci « Associer un appareil »
├── Appareils          /platform/live-cockpit/devices       [view_devices | manage_devices]
│   ├── Associer       /platform/live-cockpit/devices/pair  [manage_devices]  (QR / code, nom, application,
│   │                                                       indicateurs, 2FA — page actuelle)
│   └── Fiche          /platform/live-cockpit/devices/:id   (voir § 3)
├── Indicateurs        /platform/live-cockpit/metrics       [view_live_cockpit]  (catalogue LC-1, inchangé)
├── Profils d'affichage   — MASQUÉ jusqu'à LC-4 (aucun contrôle fictif)
└── Événements            — MASQUÉ jusqu'à LC-2/LC-3
Bouton « Paramètres » de l'en-tête — MASQUÉ tant qu'aucun paramètre réel n'existe
```

- **Un seul menu** : l'entrée « Appareils » du groupe Système disparaît ; ses anciennes URL `/platform/devices/*` redirigent (`redirect` du routeur) vers les nouvelles, pour ne casser aucun lien ni QR déjà imprimé (le QR pointe vers `/platform/devices/pair?code=…` : la redirection conserve la requête).
- **Navigation interne** : onglets en tête de l'espace (preset `pages/account-settings` — VTabs + `[tab].vue`, déjà utilisé par Platform › Paramètres), sous-pages Fiche et Associer avec retour vers l'onglet Appareils.
- **Permissions inchangées, par module** : l'entrée est visible avec `view_live_cockpit` OU `view_devices` OU `manage_devices` ; chaque onglet n'apparaît qu'avec sa permission (un opérateur « parc » sans `view_live_cockpit` voit Vue d'ensemble + Appareils ; un lecteur d'indicateurs voit Vue d'ensemble + Indicateurs).
- **Backend inchangé** : Device Manager (`platform.devices`, API `/api/platform/devices/*`, `/api/device/*`) et Live Cockpit restent deux modules ; seule la surface Platform est unifiée. Le Device Manager reste réutilisable (applications Company, pointeuses, ESP32) ; un appareil d'une autre application apparaît dans le même parc, sa fiche n'affiche simplement pas de bloc « Contenu ».
- Fichiers : `platform/live-cockpit/[tab].vue` (overview | devices | metrics) + `platform/live-cockpit/devices/[id].vue` + `platform/live-cockpit/devices/pair.vue` (pas de `devices.vue` à côté d'un dossier `devices/`, BMAD-UI-001).

## 3. Fiche d'un appareil (tout gérer depuis un seul endroit)

| Bloc | Contenu | État |
|---|---|---|
| Identité | nom, application, mode d'authentification, responsable, dates | livré DM-3 |
| Connexion | présence, dernier signal, historique des épisodes, télémétrie | livré DM-3 |
| Contenu affiché | indicateurs choisis (libellés) + « Modifier le contenu » (2FA, sans réappairage) | livré LC-1.2 |
| **Aperçu de l'écran** | la grille réelle de l'écran (`CockpitMetricGrid`), valeurs lues par l'API Platform avec les droits de l'opérateur | **nouveau LC-1.3** (fonctionnel, pas une maquette) |
| Comportement de l'écran | maintien allumé : état réel remonté par l'appareil (actif / refusé / interrompu / non pris en charge) | livré LC-1.2 (lecture) |
| Rotation des vues, animations, sons | — | **non affiché** (LC-3/LC-4) |
| Profil d'affichage | — | **non affiché** (LC-4) |
| Actions | suspendre, transférer, révoquer (2FA) | livré DM-3 |

## 4. Parcours complet

1. Opérateur : Platform › Live Cockpit › Appareils › **Associer**.
2. Appareil (tablette Android, iPhone, TV) : ouvre `/display` → QR + code.
3. Opérateur : scanne ou saisit le code, nomme, application **Live Cockpit présélectionnée**, coche les indicateurs (recherche, groupes, non attribuables grisés), 2FA → Approuver.
4. Appareil : passe **seul** sur `/display/live-cockpit` (LC-1.2), écran maintenu allumé, rafraîchi toutes les 30 s.
5. Opérateur, plus tard, depuis la fiche : modifie le contenu (2FA) → l'écran change au heartbeat suivant, **sans le toucher** ; voit l'aperçu et l'état réel de l'écran.
6. Suspension / transfert / révocation depuis la même fiche ; un droit retiré vide l'écran, qui revient à l'appairage.

## 5. Recette prévue (LC-1.3)

Navigateur réel, opérateurs non super_admin : une seule entrée de menu ; onglets selon permissions (3 profils d'opérateur) ; anciennes URL et QR redirigés ; aperçu égal à l'écran réel ; parcours § 4 de bout en bout ; aucune section non fonctionnelle visible ; contrats `PageLayoutMetaTest` / `PageModuleAlignmentTest` à jour. Modern Web Guidance : tabs / navigation, card.

## Questions à trancher (ChatGPT)

- Q1 : nom de l'onglet « Vue d'ensemble » en V1 — compteurs du parc seulement (fonctionnel), ou attendre LC-3 ?
- Q2 : l'entrée garde le libellé « Live Cockpit » même pour un opérateur qui ne gère que des appareils non-cockpit (futurs usages) ? Proposition : oui en Platform ; les usages Company auront leur propre surface.
