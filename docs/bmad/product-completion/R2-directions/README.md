# R2 — Identité graphique 2027 : trois directions artistiques

- **Statut** : proposition de conception, à arbitrer (ChatGPT, puis validation visuelle par le propriétaire). Aucun code applicatif modifié, aucun commit.
- **Date** : 2026-12-16.
- **Demande** : directive ChatGPT du 2026-12-16 (trois directions réellement distinctes, plus ambitieuses que le pilote MF-6 rejeté).
- **Cadre** : `ROADMAP-LEEZR-PRODUCT-COMPLETION.md` lot R2, `PRODUCT-COMPLETION-CC1-2026-12-16.md` §E, `M-F/MF-DS-design-system.md`, `M-F/MF6-ART-DIRECTION.md`, `M-F/MF6-REGISTER-DIRECTION.md`.

## Fichiers

| Fichier | Contenu |
|---|---|
| `direction-A-registre.html` / `.png` | A — Registre : encre et papier, titres à empattements, marge horaire |
| `direction-B-exploitation.html` / `.png` | B — Exploitation : barre de service en couleur de marque, rythme d'horaire, titres condensés |
| `direction-C-itineraire.html` / `.png` | C — Itinéraire : navigation en ligne et arrêts, plan des modules, marque en aplat |

Chaque fichier HTML est autonome : CSS en ligne, sprite SVG en ligne, aucune requête externe (vérifié : aucun `http`, `<link>`, `<script>` ni `@import`).

Chaque fichier contient, à 1440 px de large et empilés :

1. la planche de la direction : concept, construction du mot-symbole, palettes claire et sombre avec contrastes, typographie, mouvement ;
2. l'inscription, à l'étape « Entreprise », une fois le SIRET trouvé ;
3. le catalogue des modules en vue « Votre Leezr » (Operate) ;
4. le catalogue des modules en vue « Catalogue » (Persuade) ;
5. l'Accueil Company, « la journée » ;
6. une variante sombre :
   - A : Accueil ;
   - B : Accueil à 5 h, avec une autre file « À traiter » ;
   - C : « Votre Leezr » ;
7. les emplacements commerciaux :
   - limite atteinte, à l'endroit du blocage ;
   - état vide contextuel qui nomme le module.

Les PNG sont des captures pleine page rendues par Playwright 1.64.1 du dépôt `leezr`, avec le canal `chrome`, c'est-à-dire le Google Chrome installé. Rien n'a été installé.

Les données sont fictives : la société Transports Morel, ses 42 salariés, les personnes, le SIRET et les immatriculations. **Les prix (Essentiel, Pro, Pointage 2,50 €/salarié, etc.) sont fictifs.** Ce ne sont pas des tarifs Leezr : en production, ils viennent de PricingEngine / ModuleQuoteCalculator.

## Socle commun aux trois directions

Ce socle n'est pas un choix de style : il applique des décisions déjà prises.

- **Mot-symbole « leezr. »**
  - Tracé vectoriel dessiné, pas une police, différent dans chaque direction.
  - Point : couleur de marque #5D50E6 sur fond clair (5,59:1 sur blanc), couleur du texte sur fond sombre (rail d'encre, barre de service, aplat, mode sombre).
  - Implémentation : remplacer le texte de `BrandLogo.vue` par les chemins SVG. Un seul composant, comme aujourd'hui (RELEASE-FIX-01).
- **Navigation Company : 7 entrées.**
  - Accueil, Équipe, Planning et temps, Documents, Paie, Expéditions, **Modules**.
  - « Modules » est une entrée principale (arbitrage 4 ; ADR remplaçant ADR-914 A encore à rédiger).
  - Réglages vit hors des 7 entrées : pied du rail en A et C, menu du compte en B.
  - Le compteur sur « Modules » (« 1 ») compte ce qui reste à configurer, pas une offre.
- **Une seule file « À traiter » sur l'Accueil.**
  - 3 éléments au maximum, chacun avec :
    - un motif (phrase factuelle) ;
    - une source (module et fait daté) ;
    - une action verbe + objet ;
    - « Ignorer ».
  - Les faits opérationnels passent avant la ligne commerciale.
  - La ligne commerciale porte une étiquette discrète « Offre » et repose sur un fait réel : 42 salariés actifs sur 45 inclus.
  - Pas d'étincelle IA. L'étiquette « Proposé » est réservée aux éléments venus de l'IA ; ces maquettes n'en montrent aucun.
- **Emplacements commerciaux** (§E : 3 lieux plus la ligne d'Accueil) :
  - catalogue ;
  - limite atteinte, à l'endroit du blocage : montant, prorata, « Voir le récapitulatif Pro », et une issue sans achat (« Enregistrer en brouillon ») ;
  - état vide qui nomme le module ;
  - ligne « À traiter ».

  Exclus partout :
  - modale d'upsell ;
  - compte à rebours ;
  - fausse urgence ;
  - upsell vers l'Employee ;
  - paywall sur une obligation légale.
- **Catalogue en deux vues, à la même adresse** (MF-DS « Vues d'une page ») :
  - « Votre Leezr » : ce qui tourne, avec « Alimente → », une seule action principale (« Préparer les modèles de contrat ») ; les autres actions restent neutres (« Ouvrir les réglages ») ;
  - « Catalogue » : une recommandation motivée par un fait (31 conducteurs planifiés, aucune heure relevée), un vrai fragment du produit, un prix en chiffres tabulaires et une seule action principale ; les autres modules en liste, pas en grille égale ; une seule demande commerciale en ligne (« Demander un devis »), jamais en double.
- **Couleurs d'état** : le jeu « accessible » de MF6-REGISTER (#1B874B, #A3662B, #CC3D41 ; en sombre #4CC38A, #E0A458, #FF7074). **Ce choix attend toujours la décision du propriétaire.** Avec le jeu Vuexy actuel, les trois directions échouent au contraste des états.
- **Point Leezr** : la signature MF-6 est conservée dans les trois directions.
  - Plein = fait / en service.
  - Anneau = à faire.
  - Anneau gris = non concerné.
  - Toujours un point **et** un mot.

## Direction A — Registre

**Concept.**
- Leezr comme le registre bien tenu d'une PME de transport.
- Rail d'encre (la marque mêlée au noir, #1A1633), papier chaud (#F5F2EC), titres en Newsreader : les noms de personnes et de sociétés y prennent le poids d'un acte.
- Signature : **la marge du registre**. Chaque liste a une colonne de marge (heure, date, « depuis »), séparée d'un filet vertical. Le point dit l'état.
- Prolonge le monde « bureau / dossier » de MF6-REGISTER, en le portant jusqu'au chrome.

**Mot-symbole.**
- Monolinéaire, trait de 22 u pour une hauteur d'x de 100 u.
- « e » ronds avec une barre inclinée de 10 u (le geste de la plume).
- « l » terminé par une queue qui touche le premier « e » ; « z » à angles vifs ; « r » à épaule tendue.
- Point : cercle de rayon 14 posé sur la ligne de base. Approche serrée (12 u).

**Typographie** (OFL).
- Newsreader 500 : titres 44 / 36 / 24, montants clés.
- Instrument Sans 400 / 500 : interface 16 / 15 / 13.
- Chiffres tabulaires.

**Navigation.**
- Rail vertical d'encre.
- Entrée active : fond #2B2652 et point #9C94FF en fin de ligne, sans barre latérale (refusée par le plancher de qualité).
- Fil d'Ariane en tête, au lieu d'un sur-titre.

**Hiérarchie.**
- Titre de page en serif à 44 px, une phrase de contexte.
- Contenu en panneau ; informations de référence sur un encart à droite (offre, inclus).

**Surfaces.**
- Canevas papier, panneau blanc (filet et ombre douce décalée), encart #EEEAE2.
- Sombre : canevas #13111F, panneau #1B1830, sans ombre.

**Couleurs et contrastes** (calculés selon la formule WCAG 2.x).

| Paire | Clair | Sombre |
|---|---|---|
| Texte / canevas | #1C1A2B / #F5F2EC 15,26 | #EDEBF7 / #13111F 15,81 |
| Texte / panneau | 17,05 | 14,61 |
| Texte secondaire / encart | #5B566A / #EEEAE2 5,87 | #A9A5C2 / #24203D 6,56 |
| Texte tertiaire / canevas | #696376 5,15 | #8C88A6 / #1B1830 5,07 |
| Marque / panneau | #5D50E6 5,59 | #8C82FF 5,53 |
| Texte sur primaire | blanc 5,59 | #14112B 5,90 |
| Marque-texte / teinte | #4337C9 / #ECEAFD 6,75 | #A9A2FF / #26214A 6,65 |
| Rail : texte / secondaire / repère | 14,91 / 7,23 / 6,71 | 16,58 / — / — |
| À faire sur ligne teintée | #8A5320 / #F6EBDD 5,35 | #E0A458 / #3A2C1C 6,18 |

**Interactions.**
- Changements d'état en 160 ms ease-out ; pression à `scale(.98)`.
- Un seul moment signé : à la validation d'une ligne, un trait se trace sous la ligne (240 ms).

**Clair et sombre.**
- Le rail reste sombre dans les deux modes : c'est l'identité.
- En sombre, le papier devient une encre bleutée et la marque passe à #8C82FF, comme le prévoit la palette sombre générée (ADR-743 corrigé).

**Placements commerciaux.** Titres en serif, ton d'acte (« Votre offre couvre 45 salariés »).

**Forces.**
- Distinction immédiate face aux SaaS RH (personne n'y met de serif ni d'encre).
- Calme et crédible pour la paie et les contrats.
- Prolonge directement /register déjà livré, donc le moins de rupture.

**Risques.**
- Peut sembler « juridique », ou froid pour l'exploitation terrain.
- La serif exige de vrais fichiers de police auto-hébergés (dans la maquette, ce sont des substituts locaux : Iowan Old Style / New York).
- La colonne de marge prend 100 px sur les listes : à replier sous 1024 px.

## Direction B — Exploitation

**Concept.**
- Leezr comme le tableau de service d'un dépôt.
- Une barre de service pleine, couleur de marque profonde (#241C6B) : la navigation horizontale, les 7 entrées en un coup d'œil.
- Titres condensés ; chaque écran calé sur le rythme en colonnes d'un horaire : heure, quoi, qui, où, état.
- Signature : **l'heure en tête de ligne en chiffres à chasse fixe, et le trait « maintenant » qui coupe le tableau.** C'est l'exemple même de `mode-operate.md` : « a schedule set in a timetable's column rhythm ».
- À l'inscription, l'espace s'assemble dans sa propre barre : on voit les 7 entrées de la future navigation se préparer, et les étapes s'affichent dans la barre.

**Mot-symbole.**
- Condensé, trait de 26 u.
- « e » elliptiques de 70 × 100 u avec une barre horizontale et une ouverture à 45° ; « l », « z » et « r » à coupes droites.
- Point de rayon 16, plus lourd, pour rester lisible à 24 px dans la barre. Approche de 10 u.

**Typographie** (OFL).
- Archivo, variable : titres en largeur 75 %, graisse 600 (52 / 46 / 24) ; interface en largeur 100 %, 400 / 500.
- IBM Plex Mono **uniquement** pour les heures, les immatriculations et les compteurs : ce sont des données ; jamais pour des libellés.

**Navigation.** Barre horizontale ; entrée active sur fond #3A2F9E ; recherche ⌘K dans la barre ; société et utilisateur à droite.

**Hiérarchie.**
- Bandeau de contexte blanc : fil d'Ariane, titre condensé, onglets de vue soulignés.
- Puis une ligne de faits, puis le tableau.

**Surfaces.**
- Plates, sans ombre ; filets plus marqués ; rayon de 6 px.
- Canevas gris froid #EEF0F4, panneaux blancs, en-têtes de tableau sur encart #E4E7EE.

**Couleurs et contrastes.**

| Paire | Clair | Sombre |
|---|---|---|
| Texte / canevas | #121521 / #EEF0F4 15,94 | #E8EAF2 / #0D0F17 15,92 |
| Texte secondaire / encart | #4F5566 / #E4E7EE 6,01 | #9EA4B5 / #1F2331 6,28 |
| Texte tertiaire / encart | #5E6475 4,77 | #858B9C / #161925 5,14 |
| Barre : blanc / liens / actif | 14,45 / #C4BFF2 8,31 / 10,09 | #1B1550 : 16,54 / #B9B3EE 8,46 |
| Marque / panneau | 5,59 | #8C82FF 5,63 |
| Texte sur primaire | blanc 5,59 | #0D0F17 6,15 |
| À faire sur ligne teintée | #8A5320 / #F7EEE3 5,48 | #E0A458 sur teinte 6,84 |

**Interactions.**
- 150 ms ease-out.
- Le trait « maintenant » glisse d'une ligne à l'autre au changement d'heure (transform, 300 ms). C'est le seul mouvement signé.

**Clair et sombre.** Le mode sombre est pensé pour la scène réelle : le dépôt à 5 h, l'écran du responsable d'exploitation (plancher de qualité : « light or dark picked by the physical use scene »). La variante sombre montre une autre journée, avec un vrai incident : une tournée sans conducteur.

**Placements commerciaux.**
- Dans le même registre de tableau.
- La recommandation est la ligne ouverte de la table d'offres, avec son fragment produit (relevé avec immatriculations).
- La limite atteinte est une ligne d'état dans le formulaire.

**Forces.**
- La plus « métier transport ».
- La plus dense : idéale pour l'Operate, qui représente environ 75 % des surfaces.
- Barre en couleur de marque : un chrome engagé, sans aucun dégradé.
- S'appuie sur `HorizontalNavLayout`, déjà présent dans `@layouts`.

**Risques.**
- La navigation horizontale limite à 7 entrées : impossible d'en ajouter une huitième sans menu.
- Les sous-pages (Équipe › Personnes, Embauches…) demandent le gabarit « rail de sections » de MF-DS dans la page.
- Danger d'un « costume » d'horaire si la police à chasse fixe déborde sur les libellés.
- Sur téléphone, la barre doit devenir un menu (390 px non maquetté).

## Direction C — Itinéraire

**Concept.**
- Leezr comme la ligne qui relie tout ce que fait l'entreprise.
- La navigation est une ligne et ses arrêts : le point Leezr devient l'arrêt où l'on se trouve.
- Les modules se lisent comme un plan de réseau : « Alimente → » devient une vraie liaison.
- La journée est une ligne horaire.
- La marque n'est plus un accent mais un **aplat plein**, sur les surfaces Persuade seulement (bandeau d'inscription, recommandation du catalogue), jamais en dégradé.
- Signature : **le rail en ligne et arrêts**, repris par le plan des modules et par le mot-symbole.

**Mot-symbole.**
- Géométrique et large, trait de 20 u, terminaisons et jonctions rondes.
- Les deux « e » sont circulaires (104 u), resserrés (8 u) et **traversés par une seule barre continue de 196 u** : la ligne.
- « r » en quart de cercle ; point de rayon 15, posé comme un arrêt.

**Typographie** (OFL).
- Bricolage Grotesque 600 : titres 58 / 48 / 26, approche −0,02 em.
- Figtree 400 / 600 : interface 16,5 / 15 / 13,5.

**Navigation.**
- Rail sur le canevas, sans fond propre : une ligne verticale de 2 px et des arrêts.
- Arrêt actif plein, à la couleur de marque, grossi à 1,28.

**Hiérarchie.**
- Grands titres.
- Bandeau « Prochain arrêt » : la seule action qui compte sur « Votre Leezr ».
- Plan, puis liste.

**Surfaces.**
- Canevas lilas #F3F1FE, panneaux blancs de rayon 16, encart #E9E6FB.
- Aplat de marque #5D50E6, identique dans les deux modes.

**Couleurs et contrastes.**

| Paire | Clair | Sombre |
|---|---|---|
| Texte / canevas | #1D1A3A / #F3F1FE 14,93 | #EEEBFF / #100E24 16,18 |
| Texte secondaire / encart | #555079 / #E9E6FB 6,11 | #ABA6D6 / #221E4A 6,77 |
| Texte tertiaire / canevas | #6A6591 4,85 | #8A85B8 / #19163A 5,03 |
| Marque / canevas | 5,01 | #8F85FF / #19163A 5,72 |
| Texte sur primaire | blanc 5,59 | #100E24 6,27 |
| Aplat : blanc / texte d'aplat | 5,59 / #F1EFFF 4,93 | idem |
| Bouton blanc sur aplat (texte #4A3DD1) | 7,29 | idem |

**Interactions.**
- L'arrêt actif grossit au changement de page (200 ms, courbe exponentielle) : c'est le seul geste signé.
- Le reste en 160 ms, sur la couleur.

**Clair et sombre.**
- L'aplat de marque ne change pas.
- Les lignes du plan passent en #8F85FF et en texte clair.

**Placements commerciaux.**
- La recommandation est la seule grande surface couleur de marque de l'application, avec son fragment produit sur blanc.
- Les autres placements restent neutres.

**Forces.**
- La plus ambitieuse et la plus « propre à Leezr ».
- Le plan des modules rend visible le mécanisme unique du produit (les modules s'alimentent).
- La couleur de marque devient enfin une matière.
- Le mot-symbole raconte la même idée.

**Risques.**
- Le plan des modules est un **composant nouveau**, sans équivalent Vuexy : il faut l'inscrire au registre des UI manquantes de `06-ui-policy.md`, obtenir l'accord, et le générer depuis le graphe réel des dépendances des modules, jamais le dessiner à la main. Une liaison fausse serait une fausse affirmation.
- L'aplat violet doit rester rare : sinon c'est le « violet SaaS ».
- Les boutons en pilule sur toute l'interface sont un signe unslop (« every element a full pill ») : à réserver aux boutons et au sélecteur de vue ; champs à 12 px, panneaux à 16 px.
- Le rail en ligne doit tenir les groupes (Équipe › Personnes…) : ce sont des arrêts secondaires, non maquettés.

## Comparaison

| | A Registre | B Exploitation | C Itinéraire |
|---|---|---|---|
| Monde | dossier, registre, encre | tableau de service du dépôt | ligne, arrêts, plan de réseau |
| Chrome | rail vertical d'encre | barre horizontale couleur de marque | rail en ligne sur canevas teinté |
| Couleur de marque | accent + rail mêlé au noir | barre profonde + accent | aplat plein (Persuade) + accent |
| Titres | Newsreader (serif) | Archivo condensé | Bricolage Grotesque |
| Densité | moyenne | forte | aérée |
| Signature | colonne de marge | heure à chasse fixe + trait « maintenant » | ligne et arrêts, plan des modules |
| Rupture avec l'existant | faible (prolonge /register) | moyenne (navigation horizontale) | forte (nouveau composant de plan) |
| Composant nouveau | aucun | aucun | plan des modules |
| Point fort | confiance (paie, contrats) | terrain, exploitation | mémorisation, différenciation |
| Risque principal | froideur, « juridique » | costume d'horaire, 7 entrées figées | violet trop présent, vérité du plan |

## Skills appliqués (règles écrites seulement)

Les scripts de ces skills ne sont pas installés (`.claude/skills/PROVENANCE.md`). Aucun contrôle automatique n'a donc tourné : ni `impeccable context`, ni `concept-seed`, ni `shot`, ni le `copy-lint` de taste, ni les scripts unslop.

- **impeccable**
  - Mode par surface :
    - Operate : « Votre Leezr », Accueil ;
    - Persuade : /register, « Catalogue », limite atteinte.
  - `mode-operate.md` : le monde ne prête que type, palette, densité et une signature ; les contrôles restent standard. Les trois directions gardent des boutons, onglets, tableaux et champs ordinaires.
  - « A grey screen with one accent colour is the category default » : c'est pourquoi chaque direction engage le chrome (rail d'encre, barre de marque, canevas teinté).
  - `new-work-world.md` : la règle « derive from the audience's world, not from the tools they operate » est appliquée, avec un écart assumé pour B. B emprunte la tradition graphique de l'horaire (une affiche, pas un outil) ; l'exemple figure dans `mode-operate.md`.
  - **Non fait : le tirage `concept-seed`.** Le lanceur est absent. Les trois directions sont donc dérivées à la main, pas tirées au sort ; la « category standard » n'est pas proposée en carte.
- **unslop** (`references/signs.md`)
  - Aucun dégradé, aucun halo, aucune lueur, aucun sur-titre en capitales espacées, aucun emoji.
  - Une action principale par bloc ; chiffres tabulaires.
  - Le violet de marque est conservé (la marque gagne) ; les aplats violets sont pleins, jamais en dégradé.
- **taste-skill** (Persuade seulement : `references/copy.md`, `references/cards.md`)
  - h1 d'inscription qui nomme la catégorie : « logiciel RH et exploitation… transport ».
  - Un fait dur au premier écran : SIRET, convention IDCC 16, effectif.
  - Boutons verbe + objet (« Ajouter le pointage », « Préparer les modèles de contrat », « Demander un devis ») ; jamais « En savoir plus ».
  - Offre sur un panneau avec un vrai fragment du produit, à taille réelle.
  - Deux affirmations inventées ont été retirées pendant le travail : « Comptez 5 minutes » et « Autres métiers, ouverture en 2027 ».
- **ui-ux-pro-max** (données seulement)
  - Contraste 4.5:1, focus visible, cible ≥ 24 px (web), une action principale, divulgation progressive.
  - Licences OFL vérifiées dans `data/google-font-licenses.json` : Newsreader, Instrument Sans, Archivo, IBM Plex Mono, Bricolage Grotesque, Figtree (« verifiedAt 2026-08-13 »).

**Conflits et arbitrages**

| Conflit | Arbitrage |
|---|---|
| Unslop (chrome neutre) contre impeccable (chrome engagé) | Impeccable, suivant §E. |
| Unslop (titres 400-500) contre MF-6 (400 / 600) | A en 500 (serif) ; B et C en 600, suivant MF-6. |
| Impeccable bannit le sur-titre ; MF-DS prévoit « domaine › groupe » | Un vrai fil d'Ariane cliquable. |
| MF-6 (« un accent rare ») contre l'aplat de C | Limité aux surfaces Persuade. Si l'aplat est retenu, le propriétaire doit valider cet écart à MF-6. |

## Audit des signes unslop et vérification du gabarit

| Signe | A | B | C |
|---|---|---|---|
| Dégradés, halos, verre, taches | aucun | aucun | aucun (aplat plein) |
| Sur-titre ou capitales espacées | aucun | aucun | aucun |
| Bandeau « gros chiffres » | aucun (faits en une ligne, chacun cliquable) | la ligne de faits de « Votre Leezr » n'est pas cliquable → **à rendre cliquable** (règle MF-DS) | aucun |
| Cartes égales côte à côte | la section « emplacements » (panneaux de démonstration) | idem | idem |
| Pastilles partout | non | non | **partiel** : boutons, recherche et sélecteur en pilule → à limiter |
| Police à chasse fixe en costume | non | limitée aux données (à surveiller) | non |
| Badges | « Offre » en texte discret, une fois | idem | idem |
| Emoji, étincelle IA | aucun | aucun | aucun |

**Vérification du gabarit** (si l'on remplace « Leezr » par un autre produit, l'écran convient-il encore ?).
- **A : passe de justesse.** Encre + serif pourrait habiller un autre SaaS « premium » ; ce qui ancre, c'est la colonne de marge et le dossier de l'entreprise.
- **B : passe pour la logistique,** mais pourrait convenir à un TMS concurrent : la part RH (contrats, congés) doit garder sa place dans la file.
- **C : passe nettement.** Le plan « Alimente → » et le mot-symbole à barre continue ne décrivent que Leezr.

## Plancher de qualité impeccable (`craft-floor.md`) vérifié sur les rendus

Vérifié sur les captures, à 1440 px seulement.

- **Contraste.**
  - Toutes les paires texte / fond utilisées sont listées ci-dessus, avec un ratio ≥ 4.5:1.
  - Trois échecs ont été trouvés et corrigés pendant le travail :
    - A, texte tertiaire #7A7486 sur papier (4,02) → #696376 ;
    - A et B, « À configurer » sur ligne teintée (≈ 4,0) → encre d'avertissement #8A5320 ;
    - C, texte sur aplat #E4E1FF (4,40) → #F1EFFF.
- **Profondeur.** Les ombres ont un décalage et un flou doux (A, C) ; B est plat. Aucun halo coloré.
- **Typographie.**
  - Lignes de texte ≤ 66 ch, approche ≥ −0,025 em, une échelle à 3 ou 4 tailles par écran.
  - `text-wrap: balance` sur les titres de recommandation.
- **Mouvement.** Un seul geste signé par direction, `prefers-reduced-motion` respecté.
- **États.**
  - Montrés : focus (bouton principal de l'inscription, champ actif), sélection (vue, entrée de navigation), avertissement, vide, limite atteinte.
  - **Non montrés** : survol, chargement, erreur, désactivé.
- **Navigateur.** Sélection teintée (A) ; anneaux de focus à la couleur de marque. Barres de défilement et curseur non traités.
- **Copie.** Langage du produit, boutons verbe + objet, pas d'exclamation.

## Composants existants qui portent chaque partie

Politique UI : composants App*, presets ; `@core` et `@layouts` restent intacts. La direction passe par les jetons (`_identity.scss`, `palette.js`), les surfaces et la typographie.

| Partie | A | B | C |
|---|---|---|---|
| Coquille | `VerticalNavLayout` (`@layouts`) ; rail sombre par jetons (variante semi-sombre déjà prise en charge par `BrandLogo on="contrast"`) | `HorizontalNavLayout` + `HorizontalNavLink` (`@layouts`), barre par jetons | `VerticalNavLayout`, arrêts par CSS de thème sur `VerticalNavLink` (pseudo-éléments) |
| Logo | `BrandLogo.vue` → SVG A | `BrandLogo.vue` → SVG B | `BrandLogo.vue` → SVG C |
| En-tête de page, vues | `AppPageHeader` + `AppSegmented` | `AppPageHeader` + `VTabs` | `AppPageHeader` + `AppSegmented` |
| Faits du jour | `AppStatStrip` (une ligne) | `AppStatStrip` + panneau `VList` | phrase dans `AppPageHeader` + `VList` |
| Liste des modules | `VDataTable` / `VTable`, gabarit Liste MF-DS | `VDataTable` | **composant de plan nouveau** + `VList` |
| États | `AppStatusText` (point + mot) | idem | idem |
| File « À traiter » | `HomePrioritiesSection` / `HomeDecisions` (existants), restylés | idem, en `VTable` | idem |
| Journée | `VTable` avec colonne de marge | `VTable` | `VTimeline direction="horizontal"` (Vuetify) |
| Recommandation | `VCard` en panneau + `VTable` (fragment) | ligne de `VDataTable` dépliée | `VSheet color="primary"` + `VTable` |
| Limite atteinte | `AppAccessState` (ADR-839) | `AppAccessState` | `AppAccessState` |
| État vide contextuel | `AppEmptyState` | `AppEmptyState` | `AppEmptyState` |
| Inscription | composants MF6-register existants (route, dossier), restylés | idem ; étapes dans l'`AppBar` | idem ; route en bandeau |

## Accessibilité

- Navigation dans un `<nav>` avec `aria-current="page"`.
- Vues : en A et C, `role="group"` + `aria-pressed` ; en B, de vrais onglets (`role="tab"`).
- Étapes : en A et C, une liste ordonnée avec `aria-current="step"` ; en B, une liste avec rôles (balisage à améliorer pendant la réalisation).
- Résultat SIRET annoncé (`role="status"`). Mot-symbole : `role="img"` + `aria-label="Leezr"`.
- Plan des modules (C) et ligne horaire (C) : SVG avec `role="img"` et un `aria-label` qui décrit les liaisons. Réalisation : une liste équivalente doit exister (elle est sous le plan) ; le SVG ne doit jamais être la seule source.
- L'état n'est jamais porté par la couleur seule : toujours un point et un mot.
- « Ignorer » est un vrai bouton à libellé visible.
- Cibles : les boutons font 32 à 48 px (≥ 24 px WCAG 2.2 web). **Pour l'Employee mobile, 44 px restent exigés** ; non maquetté ici.
- **Non fait** : aucun audit axe sur ces maquettes, aucune vérification au lecteur d'écran, aucun test au clavier (fichiers statiques).

## Ce qui n'a pas été fait (honnêtement)

- **Pas de maquettes 1024 / 390 px** : ni téléphone, ni iPhone réel du propriétaire. Pourtant, le critère R2 inclut l'iPhone réel.
- **Polices non embarquées.** Aucune requête externe n'était autorisée et aucun fichier de ces polices n'est présent sur la machine ; les rendus utilisent des substituts locaux :
  - Iowan Old Style / New York pour Newsreader ;
  - Avenir Next Condensed pour Archivo étroit ;
  - Avenir Next pour Bricolage et Figtree ;
  - Helvetica Neue ;
  - SF Mono / Menlo pour Plex Mono.

  Le rendu final sera plus typé. La réalisation devra auto-héberger les fichiers OFL.
- **Modern Web Guidance non consulté** pour ces maquettes jetables : à faire au moment du code.
- **Tirage `concept-seed` d'impeccable, `impeccable shot` et copy-lint de taste non exécutés** (scripts non installés).
- **Pas de prototype interactif.** Les mouvements sont décrits, pas animés.
- **Ce que le plan de C représente est indicatif** : les liaisons s'appuient sur les « Alimente » visibles dans les captures MF-6 (Absences → Paie, Documents RH → Contrats → Signature). Le graphe complet des modules n'a pas été relu.
- **Sous-pages et groupes de navigation non maquettés** (Équipe › Personnes, Embauches…), pas plus que les étapes 2 à 4 de l'inscription.
- **Hypothèses non vérifiées dans le code** :
  - la ligne commerciale « Plus que 3 places » suppose une offre plafonnée en salariés (45). C'est un exemple ; les vraies limites viennent de `CompanyEntitlements` ;
  - le module « Pointage » de la recommandation suppose une offre qualifiée.
