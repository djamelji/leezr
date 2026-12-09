# ADR-962 — Compléments demandés par la relecture (ChatGPT) : recette visuelle, plan hybride, avant/après, critères

## 1. Réconciliation (voir `04-devenir.md`)
130 identifiants → **128 pages** (X-009 et X-010 sont des renvois vers E-006 / E-007) → **126 fichiers** (`/home` et `/dashboard` sont inventoriés côté gérant C-066/C-065 et côté salarié E-006/E-007). Chaque identifiant a un devenir : Conservé 26 · Simplifié 46 · Fusionné 8 · Déplacé 6 · Recomposé 17 · Supprimé 27 (13 pages dev-only hors build de production, 14 souches de redirection dont l'ancienne adresse reste servie par un alias) — **aucune fonction supprimée**.

## 2. Recette visuelle représentative (clone de recette, 2026-12-09)
`tests/e2e/ui962-captures.spec.js` (Playwright, lecture seule) : 3 espaces, **ordinateur 1440×900 et téléphone 390×844**, 4 profils (gérant, chauffeur, administrateur Platform, visiteur). Captures + mesures (hauteur, onglets, boutons, champs, débordement horizontal, clés i18n brutes, numéros d'ADR, erreurs JS) dans `captures/`. 26 écrans × 2 formats ; Platform suivi par les **10 entrées réelles du menu** + fiches métier, module, pays.

| Constat visuel | Écran | Mesure |
|---|---|---|
| Deux widgets de démarrage concurrents (anneau « 71 % mise en service » et liste « Bienvenue sur Leezr 5/7 ») ; compteurs incohérents (« À traiter : 3 sujets » vs « 2 décisions + 2 autres éléments ») | C-066 accueil gérant | — |
| Page « Fonctionnalités » : **7 647 px** de haut sur téléphone, 51 boutons, 489 mots | C-021 | ×9 l'écran |
| Fiche métier Platform : **6 662 px** sur téléphone, 949 mots, 39 boutons, ouverte sur l'onglet Règles | P-023 | — |
| Cockpit Platform : 4 126 px sur téléphone | P-001 | — |
| Fiche pays : champ « SVG du drapeau » en code brut, « Locale », « Ordre de tri » ; rangée sous Paramètres (menu « Paramètres » surligné) | P-025 | 4 niveaux |
| Messagerie Platform : 111 boutons sur un écran | P-nav02 | — |
| Gestion des accès : « ADR-801 » affiché | P-nav07 | — |
| Chauffeur : « Mes livraisons » → « Accès en attente de validation » (droits du rôle à confirmer par le gérant) alors que son accueil dit « Rien ne vous attend pour le moment » | E-002 / E-007 | impasse |
| Accueil chauffeur : 28 mots, une seule carte « 0 documents à régulariser » | E-007 | écran vide |
| Planning ouvert par URL quand le module n'est pas activé : page propre « Activer dans Modules » (correct) mais le groupe « Planning & temps » reste au menu | C-038 | — |
| Adresses sans onglet → **404** (`/platform/billing`, `/platform/settings`), encore utilisées par le bouton retour d'une facture et la notification « paiement reçu » → **corrigé ADR-962.2** (redirection vers l'onglet par défaut, vérifié par la spec) ; la 404 sort du layout (H1) | P-005 / P-030 | corrigé |
| Aucun débordement horizontal mesuré, aucune erreur JS, aucune clé i18n brute sur les 26 écrans | tous | ✔ |

Limites : données d'une société de recette (peu de volume) ; profils « ancien salarié » et « droits limités » à ajouter au lot H3 ; aucun écran n'a été modifié.

## 3. Plan hybride (recommandé par ChatGPT, retenu comme proposition)
Fondations du plan A + simplifications de parcours indispensables du plan B, **par parcours** et non par couche. Chaque lot : recette ordinateur + téléphone, profils limités, captures avant/après, ADR.

| Lot | Contenu | Pages (04-devenir) |
|---|---|---|
| **H0** | Bloquants confiance / sécurité : CGU + confidentialité à l'inscription ; signature OTP robuste ; désinscription sur clic ; parrainage stable au rechargement ; « livrée » confirmée + annulable ; garde du hub Réglages ; modules vendus sans écran retirés de l'offre ; landing alignée sur l'existant | 9 |
| **H1** | Fondations : menus dynamiques (modules / métier / plan / droits, groupe métier nommé par son manifeste), vocabulaire (chasse au jargon, ADR, anglais), un composant d'état vide, adresses sans onglet → onglet par défaut, 404 dans le layout, souches → alias, pages dev hors production | 27 |
| **H2** | Activation Company : inscription 3 étapes sans rien redemander ; **une** mise en service (assistant RH relié à l'accueil, un seul widget, compteurs cohérents) ; premier salarié ; première opération | 11 |
| **H3** | Workforce & salarié : fiche personne unique, contrat, pointage (un seul endroit par profil), planning et absences découpés ; « Mon espace » (ADR-947) avec accès direct pointage / livraisons ; le chauffeur voit pourquoi un accès attend | 17 |
| **H4** | Documents, paie, métier : unifier sans fusionner des fonctions distinctes ; paie sans vocabulaire de moteur | 11 |
| **H5** | Platform (ADR-919 respecté, pas d'entrée Réglementaire) : Pays sous Offre › Catalogue (2 niveaux), facturation unifiée, audit unique, notifications uniques, fiches module / métier / entreprise découpées, formulaires au lieu de JSON / SVG brut | 29 |
| **H6** | Responsive, accessibilité, industrialisation : tableaux serveur paginés, mode mobile, recette transversale finale | 24 |

## 4. Avant / après (écrans représentatifs, presets Vuexy existants uniquement)
- **Accueil gérant (C-066)** — avant : bandeau + anneau 71 % + carte « À traiter » + liste « Bienvenue 5/7 » + vue d'ensemble, compteurs divergents. Après : bandeau (une phrase, un compteur) · **« À traiter »** unique (décisions + documents + paie + mise en service comme UNE ligne « Terminer la mise en service : 2 étapes ») · vue d'ensemble. Presets : hero existant, `AppCardList`, widgets existants.
- **Accueil chauffeur (E-007)** — avant : « Rien ne vous attend » + carte « 0 documents ». Après : pointage (une touche) · prochaines livraisons · ce qui attend (dont « accès aux livraisons en attente de votre responsable » quand c'est le cas). Presets : cartes d'actions existantes, liste.
- **Fonctionnalités (C-021)** — avant : 7 647 px sur téléphone. Après : liste compacte par domaine (actif / disponible), détail dans le tiroir existant, achat au seul endroit « Abonnement ».
- **Fiche pays (P-025)** — avant : 4 niveaux, SVG brut. Après : Offre › Catalogue › Pays (2 niveaux), drapeau choisi (aperçu), règles datées avec leur origine (ADR-960).

## 5. Critères mesurables de réussite (mesurés par la même spec Playwright)
1. Profondeur ≤ 2 niveaux (menu → onglets) sur 100 % des pages.
2. Zéro numéro d'ADR, clé i18n brute ou libellé anglais côté Company / salarié / public ; Platform : zéro hors écrans techniques assumés.
3. Téléphone (corrigé après relecture : pas de plafond de hauteur rigide) : action principale visible sans défilement, informations prioritaires dans le premier écran, contenus secondaires repliés ou en onglets ; zéro débordement horizontal, zéro action inaccessible, zéro tableau illisible (liste en cartes). Repères suivis : C-021 7 647 px, P-023 6 662 px.
4. Une seule entrée « À traiter » et un seul parcours de mise en service ; compteurs identiques partout.
5. Chauffeur : pointer et ouvrir sa prochaine livraison en ≤ 2 touches depuis l'accueil ; jamais d'impasse sans explication.
6. Inscription : ≤ 3 étapes, zéro champ redemandé, CGU acceptées.
7. Chaque réglage d'un objet à un seul endroit (exigences d'une personne, contrats, signature).
8. 100 % des identifiants de `04-devenir.md` traités et recettés (ordinateur + téléphone, profil limité).

## 6. Qualification des permissions (demandée par la relecture, ADR-962.2)
- **Salarié avec `workforce.timesheet_view` qui voit « Temps & pointages »** : défaut de **navigation**, pas de fuite. Côté serveur, toutes les lectures sont limitées : `TimeEntryController::companyIndex` refuse la vue entreprise sans « voir tout » (403) ; `cockpitSummary`, `cockpitBoard`, `anomalies`, `active` → soi + rapports directs (`WorkforceAccess::scopeIdsOrNull` / `scopeRows`) ; `TimesheetController::index`, `statistics` → `timeScope` (soi + rapports) ; `show` → `guardEmployee`. Le salarié ne voit donc que ses propres données, dans un écran pensé pour le gérant → **H0** (rediriger vers « Mon espace › Temps » quand il n'a pas « voir tout »), sans urgence de sécurité.
- **Rôle opérationnel avec droits RH qui ne voit pas l'assistant RH** : sous-exposition (filtre de menu `surface: structure`, ADR-914.3), jamais une sur-exposition → **H1** menus dynamiques.
- **`/platform/billing`, `/platform/settings`** : adresses encore référencées (facture, notification) → redirection compatible ajoutée (ADR-962.2), même périmètre de droits que l'onglet cible.
