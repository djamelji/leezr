# R2 — LEEZR ONE : direction artistique approfondie

> **Révision 2 (2026-12-16, après-midi) : identité validée par le propriétaire, définitive.** Cette révision ne change ni la composition ni l'identité. Elle applique les corrections D2, ajoute le système de composants D1, les contrats fonctionnels D3, le diagnostic de netteté et l'étude comparative. **Ce qui suit la section « Révision 2 » est l'historique de la révision 1.** Quand un point de l'historique contredit la révision 2, c'est la révision 2 qui fait foi (navigation, inscription, compteurs, police).

## Révision 2 : ce qui change

### Documents
| Sujet | Fichier |
|---|---|
| D1 · système de design (évolution de MF-DS) + étude | `DESIGN-SYSTEM.md`, `composants-light.html/.png`, `composants-dark.html/.png`, `etude/*.png` (typographie clair/sombre + détail @2x, échelle, colorimétrie, espacements, personnalisation) |
| D3 · contrats fonctionnels de l'accueil | `CONTRATS-ACCUEIL.md` |
| Netteté : réel contre maquette | `SHARPNESS-DIAGNOSIS.md`, `nettete/` (réel et maquette en 2560, 1920, 1440, 1440@2x, 1280, 1024, 390 et 390@2x, plus `cote-a-cote-*`) |

### La navigation suit les réglages Plateforme › Paramètres › Thème
Le rail sombre n'est plus une règle de design. La nav prend la `surface` du thème qui l'habille : clair, semi-sombre (thème opposé, comme Vuexy `useSkins.js`) ou sombre. Elle se réduit (`nav_collapsed`), passe en horizontal (`layout`) et suit `skin`, `primary_color` et `content_width`. Aucun réglage n'est retiré et il n'y a pas de moteur parallèle.

| Réglage | Fichier |
|---|---|
| light, semi_dark off (défaut plateforme) | `accueil-nav-claire` |
| light, semi_dark on | `accueil-light` et toutes les maquettes « light » |
| dark | `accueil-dark` |
| nav réduite | `accueil-nav-reduite`, `accueil-nav-reduite-claire`, `accueil-dark-nav-reduite` |
| horizontal | `accueil-nav-horizontale` |
| skin bordered | `accueil-skin-bordee` |
| marque | `accueil-light-marque-teal` |
| boxed / fluid à 1920 | `accueil-light-1920`, `accueil-largeur-fluide-1920` |

La planche `etude/personnalisation.png` les réunit. L'encre `contrast` reste la signature du contenu : bandeau, bannière, panneau d'inscription.

### Corrections D2
1. **Surfaces** : canevas clair proposé #F3F2F7, contre #F8F7FA. Le rapport panneau/canevas passe de 1,07 à 1,11. On passe par la surcharge `background` existante. Le texte reste à ≥ 12,3:1, le secondaire à 4,98 et la primaire à 5,02. Comparaison : `accueil-light-canevas-actuel` contre `accueil-light`, et `etude/colorimetrie.png`.
2. **Compteurs cohérents** : 9 modules partout. Le détail est de 6 en service, 1 à configurer, 1 indisponible et 1 non activé, avec « 5 inclus » ; l'onglet indique aussi 9. Tous les compteurs sont calculés à partir des mêmes lignes.
3. **Mes modules : trois dimensions et trois langages visuels**, avec une légende.
   - Formule : étiquette « Inclus dans votre formule / En option · prix / Sur devis ».
   - Activation : interrupteur + « Activé / Non activé ».
   - État : point Leezr + « En service / À configurer / Indisponible », affiché seulement si le module est activé.
   - Sources : voir `DESIGN-SYSTEM.md` §3.
4. **Catalogue à l'échelle** : recherche, 7 domaines avec compteurs, tri, 6 lignes puis « Afficher 6 solutions de plus » (6 sur 24), section « En préparation ». Chaque ligne porte sa disponibilité commerciale (en option, inclus, sur devis, formule supérieure).
5. **Module non qualifié** : Discipline (et Suivi de flotte, `preview`) apparaissent sous « En préparation », **sans prix ni action**.
   - Écart relevé : le manifeste de Discipline ne déclare pas de `commercialStatus`, il vaut donc `available` par défaut. La qualification ne tient qu'à la base.
6. **Inscription, étapes 1 à 4, selon le vrai parcours** (`register/index.vue:87` : company → [convention] → [scope] → prepared → account → summary).
   - Étape 1 : **le métier est choisi par l'utilisateur, avant le SIRET**. Il est présélectionné seulement s'il est seul et reste modifiable. Le SIRET remplit l'identité mais n'impose jamais le métier. La convention n'est **pas** confirmée à cette étape.
   - Convention (étape insérée si plusieurs candidates) : aucune présélection, option « Je ne sais pas ».
   - Configuration : besoins, ce que Leezr a préparé, **case de confirmation de la convention**, formule mensuelle ou annuelle, options repliées et jamais cochées.
   - Compte : règles de mot de passe et erreur « e-mail déjà utilisé ».
   - Récapitulatif : montant calculé côté serveur, essai, code promo, garanties.
   - Les maquettes coiffure et restaurant de la révision 1 sont **retirées** : ces JobDomain n'existent pas (`JobdomainRegistry` : `logistique` seul).
   - Constat à arbitrer (non dessiné) : aucune case CGU ni consentement n'existe dans le parcours actuel.
7. **Promotions sur mobile** : l'encart devient une ligne compacte (titre, « 42 sur 45 collaborateurs inclus », « Comparer les abonnements », fermer). C'était auparavant une carte de 260 px.
8. **iPhone** :
   - `viewport` couvert par `env(safe-area-inset-top/right/bottom/left)` sur la barre haute, la barre basse, la feuille « Plus » et la page ;
   - barre basse en `position: fixed` ;
   - page réservant `96 px + safe-area-bottom` ;
   - `scroll-padding-bottom` pour qu'un élément atteint au clavier ne passe jamais sous la barre.
9. **États interactifs** : survol, focus visible (anneau de 2 px, à la couleur d'accent de la nav sur une nav sombre), actif et désactivé sur les boutons, la nav, les puces, les lignes, les champs et les options. Tableau complet dans `composants-*.png`.
10. **Date** : « Mercredi 16 décembre » (le 16 décembre 2026 est un mercredi).
11. **Libellé** : « Comparer les abonnements », libellé i18n existant `companyPlan.comparePlans`. « Comparer les solutions » n'existait pas.
12. **Correction de la révision 1** : Poppins **n'a pas** de chiffres tabulaires (`tnum` sans effet, mesuré). La mention « chiffres tabulaires partout » était fausse ; voir `DESIGN-SYSTEM.md` §4 pour la recommandation Inter.

### Contrôles exécutés (révision 2)
- `node _generateur/gen.mjs`, contrôle des paires de jetons : toutes ≥ 4,5:1. Minimum 4,60 en clair (nav claire et nav sombre), 4,53 en sombre, 4,50 en sarcelle sombre.
- `node _generateur/scan.cjs`, contraste de chaque nœud de texte visible des 27 HTML à 1440 et 390 : **0 échec**.
- `render.cjs` : **0 px de débordement horizontal** sur toutes les captures (1440, 1024, 390) ; 0 requête réseau.
- axe **n'a pas été passé** (non installé). Les scripts des compétences ne sont pas installés : aucune porte automatique de compétence n'a été exécutée.
- Validation sur l'iPhone réel du propriétaire : **à faire**. Les rendus 390 sont des émulations Chrome, avec des zones sûres à 0 dans Chrome bureau.

### Critère de réception permanent (toute implémentation LEEZR ONE)
Un écran n'est reçu que si les cinq points suivants sont réunis :
1. **Capture de référence contre capture du vrai navigateur, aux mêmes dimensions.** La maquette de ce dossier est comparée à l'application servie (clone marqué, jamais la DEV ou la PROD), côte à côte, en 1440 et 1440@2x, 1024 et 390@2x, comme `nettete/cote-a-cote-*`.
2. **Clair et sombre**, et chaque mode de navigation concerné (nav claire, semi-sombre, réduite, horizontale).
3. **Responsive** : 0 px de débordement à 390 ; barre basse et zones sûres ; pas de contenu masqué.
4. **Revue Design Guardian** (`.claude/agents/leezr-design-guardian.md`) : points 1 à 11, rapport au format imposé.
5. **Validation sur l'iPhone réel du propriétaire.**

Les écarts de composition, de typographie, de surfaces ou de couleur se corrigent avant réception. **Une CI verte ne valide pas la fidélité visuelle.**

---

# Historique — révision 1

- **Statut** : maquettes statiques haute fidélité, proposition de conception. Aucun code applicatif modifié, aucun commit.
- **Date** : 2026-12-16.
- **Décision de départ** : le propriétaire a retenu « LEEZR ONE » (nom de travail), définie par deux croquis ChatGPT (`reference-sketches/`). Ce dossier **perfectionne** cette direction ; il ne revient pas aux directions A/B/C (`../R2-directions/`, réutilisées seulement comme leçons fonctionnelles : file « À traiter » unique, emplacements commerciaux autorisés, point Leezr).
- **Données** : toutes fictives (Transports Morel, Bistrot Lemaire, Salon Hélène Martin, personnes, SIRET). **Prix illustratifs** repris du croquis uniquement : « 14,99 € HT/mois » et « Sur devis ». En production ils viennent de PricingEngine / ModuleQuoteCalculator.

## Fichiers

| Écran | 1440 (pleine page) | 1024 | 390 |
|---|---|---|---|
| Accueil Company, clair | `accueil-light.html/.png` | `accueil-light-1024.png` | `accueil-light-390.png` (page entière), `accueil-light-390-ecran.png` (premier écran, barre fixe), `accueil-light-390-menu.png` (feuille « Plus ») |
| Accueil Company, sombre | `accueil-dark.html/.png` | — | — |
| Modules › Découvrir, clair | `catalogue-light.html/.png` | `catalogue-light-1024.png` | `catalogue-light-390.png`, `catalogue-light-390-ecran.png` |
| Modules › Découvrir, sombre | `catalogue-dark.html/.png` | — | — |
| Modules › Mes modules (« Votre Leezr ») | `votre-leezr-light.html/.png` | `votre-leezr-light-1024.png` | `votre-leezr-light-390.png` |
| Inscription `/register` (révision 2 : transport, étapes 1 à 4) | `inscription-light`, `-convention-light`, `-configuration-light/-dark`, `-compte-light`, `-recapitulatif-light` | `inscription-light-1024.png`, `inscription-configuration-light-1024.png`, `inscription-compte-light-1024.png` | idem en `-390` |
| Inscription, sombre (restaurant) | `inscription-dark.html/.png` | — | — |
| Marque alternative (teal #0F766E) | `accueil-light-marque-teal.html/.png` | — | — |
| Espace collaborateur (navigation Employee) | `accueil-light-espace-collaborateur.html/.png` | — | — |
| Adaptation JobDomain non logistique | `accueil-light-restauration.html/.png`, `catalogue-light-restauration.html/.png` | — | — |

Chaque HTML est autonome : CSS et icônes en ligne, **aucune requête réseau** (rendu avec routes `http*` interrompues : 0 requête bloquée). Seule ressource externe : la police Poppins, lue en chemin relatif dans le dépôt (`../../../../resources/fonts/poppins/`).

Les sources de génération sont dans `_generateur/` : `gen.mjs` (importe **le vrai moteur** `resources/js/core/theme/palette.js` et produit les HTML), `render.cjs` (captures), `scan.cjs` (contrôle de contraste du texte rendu). Rendu : Playwright 1.64.1 du dépôt `leezr`, canal `chrome`, échelle 1, pleine page. Rien n'a été installé.

## Ce qui est gardé des croquis (et rien d'autre n'est changé de fond)

| Croquis | Maquette |
|---|---|
| Rail gauche sombre, mot-symbole « leezr. » en haut, sélecteur de société, Accueil / Équipe / Planning et temps / Opérations / Documents / Finance, séparateur, **Modules avec un point**, Paramètres en pied | Identique. Le point de Modules veut dire « 1 module à configurer » (texte pour lecteur d'écran), jamais « offre ». |
| Barre haute : fil d'Ariane, recherche, notifications, compte | Identique, plus le raccourci `⌘ K` et le compteur de notifications. |
| Accueil : « Bonjour, Nicolas. », bandeau sombre « Votre journée » à 4 chiffres, « Vos priorités » avec « Traiter → », encart « Leezr vous accompagne » 42/45 → « Comparer les solutions », « Activité de l'entreprise » en frise | Identique en composition. |
| Catalogue : « Développez votre entreprise. », onglets Découvrir / Mes modules / Intégrations / Nouveautés, bannière sombre « Sélection pour votre activité » avec le motif « l. » relié, « Les solutions pour votre entreprise » (icône d'identité, ligne de bénéfice, prix), « Futures intégrations » marquées « À venir » | Identique en composition. |

## Décisions de conception (ce qui a été perfectionné)

1. *(Révision 2 : seuls le bandeau, la bannière et l'inscription gardent l'encre ; la nav suit les réglages.)* **Le rail et le bandeau sont la même encre.** Leur couleur n'est pas choisie à la main : c'est le `contrast` que `buildPalette()` dérive de la marque (`mix(brand, #0E0D17, 0.86)` en clair, soit #191634 pour #5D50E6 ; très proche du #1E1B33 du croquis). Changer la marque change le rail, le bandeau et la bannière du catalogue sans retouche (preuve : variante teal).
2. **Mot-symbole plus présent** : Poppins 700, 34 px dans le rail, 40 px sur l'inscription, interlettrage −0,035 em. Le point est la couleur de marque sur fond clair (en-tête mobile, 5,59:1 sur blanc) et la couleur du texte sur fond sombre (rail, panneau d'inscription), comme décidé.
3. **Une seule teinte de marque, rare.** Sur l'Accueil la marque n'apparaît que : (a) dans l'encart commercial (étiquette, jauge, bouton — un seul groupe), (b) au repère « Maintenant » de la frise, (c) au point de Modules (nuance claire de la marque, lisible sur le rail). « Traiter » devient un bouton neutre contourné : trois boutons violets identiques (croquis) se disputaient l'action principale. « Tout consulter » passe en lien encre.
4. **Statut = point + mot, jamais la couleur seule.** Le point d'en-tête de chaque priorité (plein = à faire maintenant, anneau = à compléter) est doublé d'un mot coloré (« Échéance proche », « En attente », « À compléter »). Couleurs d'état : le jeu **accessible** désormais livré (clair #177340 / #00707D / #8F5926 / #B8373A ; sombre #42CE80 / #33C8DA / #FF9F43 / #FF9B9E) — ce sont exactement les valeurs que `buildPalette()` produit.
5. **Bandeau « Votre journée » honnête et vivant** : chaque chiffre est un lien vers sa liste et porte son contexte (« sur 42 salariés », « 24 en cours, 3 terminées »), pas de sparkline décorative. Mention « En direct · mis à jour à 11:42 » : l'écran est prévu temps réel (Reverb/Echo + polling, décision « temps réel par conception »).
6. **Encart commercial adossé à un fait réel** (42 collaborateurs actifs sur 45 inclus), étiqueté « Offre », masquable (bouton ×), une seule action. Il vient après les priorités opérationnelles. Pas de compte à rebours, pas de modale, pas d'urgence.
7. **Frise d'activité à pas réguliers** (comme le croquis) : chaque arrêt a une heure, un fait et, si besoin, un état (« 1 retard »). Le passé est en encre, l'avenir en trait clair, « Maintenant » en marque. Sur mobile elle devient verticale.
8. **Catalogue = vitrine, pas grille tarifaire.** La bannière recommande **un** module réel motivé par un fait (« 38 conducteurs sont sur la route chaque jour ») avec **une** action (« Découvrir Incidents professionnels »). La signature visuelle est le **moyeu Leezr** : le « l. » au centre, relié aux modules qui tournent déjà (traits pleins) et au module proposé (trait pointillé, nuance de marque). Le croquis renvoyait vers « Découvrir les intégrations » : corrigé, car toutes les intégrations montrées sont futures — une action ne mène jamais vers du « À venir ».
9. **Liste de solutions en lignes, pas en cartes** : tuile d'identité (une teinte par module, en famille avec les couleurs d'état), nom, bénéfice (texte du croquis), domaine, prix aligné à droite en chiffres tabulaires, chevron. Filtres par domaine. Pied de page factuel : « Prix hors taxes, à titre indicatif. Le montant exact, au prorata, s'affiche au récapitulatif avant toute activation. »
10. **Futures intégrations** : cartes égales (ce sont des objets égaux), **monogrammes neutres** (MO, GE, AZ) au lieu des logos Mobilic / Geotab / Amazon, état « À venir » en anneau gris + mot, aucune action.
11. **Mes modules** : une seule action principale (« Préparer les modèles de contrat »), la capacité (42/45, « Presque complet ») avec le **même** lien « Comparer les solutions » que l'Accueil (un seul chemin), puis le tableau des modules : état (point + mot), « Alimente » (ce que chaque module nourrit), dernière activité, action neutre. Un module inclus non activé est montré tel quel (« Non activé », « Activer »).
12. **Inscription = fiche entreprise vivante.** À gauche, sur l'encre de marque, la fiche se remplit au fil de la saisie (`aria-live`) : SIRET, activité NAF, effectif, convention proposée (anneau « à confirmer »), ce que Leezr préparera (anneau gris « étape suivante »). À droite, le formulaire : barre d'étapes (Entreprise → Votre configuration → Compte → Récapitulatif, conforme à `stepKeys` ; « Convention » et « Spécialité » ne s'insèrent que si un choix est nécessaire, ADR-918), le SIRET validé, la convention proposée à confirmer d'une case, une seule action « Continuer ». Multi-secteur : coiffure (IDCC 2596) en clair, restaurant HCR (IDCC 1979) en sombre.
13. **Navigation dynamique** : la même coque sert l'espace collaborateur (`accueil-light-espace-collaborateur`) : Ma journée / Mon planning / Mes heures / Mes absences / Mes documents / Mon profil, Préférences en pied, **pas de Modules** (pas la permission) et **aucun encart commercial** (pas d'upsell vers l'Employee). Les entrées reprennent les onglets réels de `company/my-space/[tab].vue` (today, hours, absences, documents, overview). Une entrée Company n'apparaît que si son module est actif et la permission accordée.

## Mobile (390) : barre d'onglets en bas + feuille « Plus »

- 5 entrées max (règle `bottom-nav-limit`) : Accueil, Équipe, Planning, Modules, Plus. « Plus » ouvre une feuille basse (`accueil-light-390-menu.png`) avec le sélecteur de société, Opérations, Documents, Finance, Paramètres.
- Justification : l'appareil de référence du propriétaire est un iPhone ; la barre basse est le modèle iOS (Tab Bar), à portée de pouce, et garde la navigation visible sur chaque page (pas de tiroir caché pour les destinations quotidiennes). La barre reprend l'encre du rail : la signature reste la même sur téléphone.
- En capture pleine page, la barre est placée après le contenu (classe de rendu `render-static`) ; `*-390-ecran.png` montre le comportement réel, fixe en bas du premier écran.
- 1024 : le rail reste complet (étiquettes visibles : une navigation à icônes seules nuit à la découverte) ; le contenu passe en une colonne, l'encart commercial devient une bande horizontale.
- 0 px de débordement horizontal mesuré à 390 sur tous les écrans.

## Adaptation par métier (JobDomain)

Le contenu du bandeau, des priorités, de la frise et de la sélection du catalogue est fourni par le JobDomain ; la composition ne change pas.

| | Transport (logistique) | Restauration (`*-restauration`) |
|---|---|---|
| Bandeau | En activité 38 · Tournées 27 · À traiter 3 · Couverture planning 96 % | En service 12 · Absences du jour 2 · À traiter 3 · Couverture planning 92 % |
| Priorités | Contrat, congés, planning de demain | Planning de samedi soir, congés, contrat d'extra |
| Frise | Départs, prises de poste, relève, retours | Mise en place, service du midi, coupure, service du soir |
| Sélection catalogue | « Votre flotte. Votre équipe. Un seul espace. » → Incidents professionnels | « Votre salle. Votre cuisine. Une seule équipe. » → Parrainage |
| Futures intégrations | Mobilic, Geotab, Amazon Logistics | aucune montrée (rien d'annoncé) |

Salon de coiffure ou loueur suivraient le même schéma (bandeau : en poste, rendez-vous ou sorties du jour selon les modules réellement actifs). **Attention** : aujourd'hui `JobdomainRegistry` ne déclare que `logistique`. Le JobDomain Restauration est **à venir** ; le bandeau restaurant n'utilise que des indicateurs du socle (présence, absences, planning), aucun module inventé.

## Tokens

Générés par `buildPalette(mode, brand)` (moteur canonique), complétés par des dérivés calculés dans `_generateur/gen.mjs` avec les fonctions du même moteur (`mix`, `ensureContrast`, `onColor`).

### Couleurs (marque Leezr #5D50E6)

| Rôle | Clair | Sombre | Origine |
|---|---|---|---|
| Canevas (page) | #F8F7FA | #25293C | `background` |
| Panneau | #FFFFFF | #2F3349 | `surface` |
| Creux (inset : recherche, onglets, tuiles) | #F0EFF2 | #202334 | dérivé (`mix`) |
| Texte | #2F2B3D | #E1DEF5 | `on-surface` |
| Titres | #1B1830 | #FFFFFF | encre du moteur |
| Secondaire | #6D6B77 | #AFAEC5 | `mix(text, surface)` puis `ensureContrast` sur le creux |
| Filet / filet léger | #E6E6E8 / #F0F0F1 | #484B61 / #3F4258 | texte à 12 % / 7 % (sombre 14 % / 9 %) |
| Primaire | #5D50E6 (survol #5045C6) | #9B93F0 (survol #A7A0F2) | `primary`, `primary-darken-1` |
| Encre (rail, bandeau, bannière, panneau d'inscription) | #191634 | #131126 | `contrast` |
| Rail : libellé / secondaire / actif / accent | #D6D5DA / #9E9DAA / #302D48 / #9B93F0 | #D5D4D8 / #9C9BA4 / #2B293C / #9B93F0 | dérivés de `contrast` ; accent = primaire sombre |
| Teinte de marque (encart offre) | #F4F3FD | #404264 | `mix(surface, primary)` |
| États | #177340 · #00707D · #8F5926 · #B8373A | #42CE80 · #33C8DA · #FF9F43 · #FF9B9E | `success · info · warning · error` |

Marque teal #0F766E (même moteur) : primaire #0F766E (sombre #65A7A2), encre #0E1C23, teinte #EEF5F5, accent du rail #65A7A2. Rien d'autre ne change.

### Contrastes (WCAG 2.x, tous ≥ 4,5:1)

Calculés par `contrast()` du moteur sur les tokens réellement injectés. En plus, `scan.cjs` mesure chaque nœud de texte visible des 11 HTML à 1440 et 390 contre son fond effectif : **0 texte sous 4,5:1**. Ce n'est pas axe (non installé) : axe reste à passer sur l'implémentation.

| Paire | Clair (Leezr) | Sombre (Leezr) | Clair (teal) | Sombre (teal) |
|---|---|---|---|---|
| Texte / canevas | #2F2B3D / #F8F7FA → **12,83** | #E1DEF5 / #25293C → **10,93** | #2F2B3D / #F8F7FA → **12,83** | #E1DEF5 / #25293C → **10,93** |
| Texte / panneau | #2F2B3D / #FFFFFF → **13,69** | #E1DEF5 / #2F3349 → **9,45** | #2F2B3D / #FFFFFF → **13,69** | #E1DEF5 / #2F3349 → **9,45** |
| Texte / creux (inset) | #2F2B3D / #F0EFF2 → **11,95** | #E1DEF5 / #202334 → **11,82** | #2F2B3D / #F0EFF2 → **11,95** | #E1DEF5 / #202334 → **11,82** |
| Titre / canevas | #1B1830 / #F8F7FA → **16,13** | #FFFFFF / #25293C → **14,37** | #1B1830 / #F8F7FA → **16,13** | #FFFFFF / #25293C → **14,37** |
| Secondaire / panneau | #6D6B77 / #FFFFFF → **5,22** | #AFAEC5 / #2F3349 → **5,73** | #6D6B77 / #FFFFFF → **5,22** | #AFAEC5 / #2F3349 → **5,73** |
| Secondaire / canevas | #6D6B77 / #F8F7FA → **4,89** | #AFAEC5 / #25293C → **6,63** | #6D6B77 / #F8F7FA → **4,89** | #AFAEC5 / #25293C → **6,63** |
| Secondaire / creux | #6D6B77 / #F0EFF2 → **4,56** | #AFAEC5 / #202334 → **7,17** | #6D6B77 / #F0EFF2 → **4,56** | #AFAEC5 / #202334 → **7,17** |
| Primaire (lien, bouton) / panneau | #5D50E6 / #FFFFFF → **5,59** | #9B93F0 / #2F3349 → **4,63** | #0F766E / #FFFFFF → **5,47** | #65A7A2 / #2F3349 → **4,50** |
| Primaire / canevas | #5D50E6 / #F8F7FA → **5,24** | #9B93F0 / #25293C → **5,36** | #0F766E / #F8F7FA → **5,13** | #65A7A2 / #25293C → **5,20** |
| Texte sur primaire | #FFFFFF / #5D50E6 → **5,59** | #1B1830 / #9B93F0 → **6,41** | #FFFFFF / #0F766E → **5,47** | #1B1830 / #65A7A2 → **6,23** |
| Primaire / teinte marque | #5D50E6 / #F4F3FD → **5,08** | #B3ADF4 / #404264 → **4,68** | #0F766E / #EEF5F5 → **4,96** | #8ABCB8 / #384657 → **4,57** |
| Texte / teinte marque | #2F2B3D / #F4F3FD → **12,44** | #E1DEF5 / #404264 → **7,32** | #2F2B3D / #EEF5F5 → **12,40** | #E1DEF5 / #384657 → **7,32** |
| Rail : libellé | #D6D5DA / #191634 → **11,93** | #D5D4D8 / #131126 → **12,54** | #D4D6D7 / #0E1C23 → **11,91** | #D3D5D6 / #0C151C → **12,51** |
| Rail : libellé / survol actif | #D6D5DA / #302D48 → **9,02** | #D5D4D8 / #2B293C → **9,59** | #D4D6D7 / #263339 → **8,92** | #D3D5D6 / #242C33 → **9,61** |
| Rail : actif (blanc) / actif | #FFFFFF / #302D48 → **13,17** | #FFFFFF / #2B293C → **14,14** | #FFFFFF / #263339 → **13,00** | #FFFFFF / #242C33 → **14,16** |
| Rail : secondaire | #9E9DAA / #191634 → **6,52** | #9C9BA4 / #131126 → **6,72** | #9AA0A3 / #0E1C23 → **6,56** | #999DA0 / #0C151C → **6,74** |
| Rail : secondaire / carte société | #9E9DAA / #292642 → **5,42** | #9C9BA4 / #242235 → **5,64** | #9AA0A3 / #1F2C32 → **5,42** | #999DA0 / #1D252C → **5,68** |
| Rail : accent (Modules) | #9B93F0 / #191634 → **6,49** | #9B93F0 / #131126 → **6,89** | #65A7A2 / #0E1C23 → **6,29** | #65A7A2 / #0C151C → **6,67** |
| Bandeau : chiffres | #FFFFFF / #191634 → **17,42** | #FFFFFF / #131126 → **18,49** | #FFFFFF / #0E1C23 → **17,37** | #FFFFFF / #0C151C → **18,43** |
| Bandeau : libellés | #ACABB6 / #191634 → **7,68** | #AAA9B1 / #131126 → **7,94** | #A8ADB0 / #0E1C23 → **7,67** | #A8ABAD / #0C151C → **7,98** |
| Bandeau : « en direct » | #42CE80 / #191634 → **8,60** | #42CE80 / #131126 → **9,13** | #42CE80 / #0E1C23 → **8,58** | #42CE80 / #0C151C → **9,10** |
| Succès / panneau | #177340 / #FFFFFF → **5,89** | #42CE80 / #2F3349 → **6,14** | #177340 / #FFFFFF → **5,89** | #42CE80 / #2F3349 → **6,14** |
| Succès / sa teinte | #177340 / #E8F1EC → **5,12** | #42CE80 / #324C52 → **4,53** | #177340 / #E8F1EC → **5,12** | #42CE80 / #324C52 → **4,53** |
| Info / panneau | #00707D / #FFFFFF → **5,81** | #33C8DA / #2F3349 → **6,16** | #00707D / #FFFFFF → **5,81** | #33C8DA / #2F3349 → **6,16** |
| Info / sa teinte | #00707D / #E6F1F2 → **5,04** | #33C8DA / #304B60 → **4,53** | #00707D / #E6F1F2 → **5,04** | #33C8DA / #304B60 → **4,53** |
| Alerte / panneau | #8F5926 / #FFFFFF → **5,79** | #FF9F43 / #2F3349 → **6,09** | #8F5926 / #FFFFFF → **5,79** | #FF9F43 / #2F3349 → **6,09** |
| Alerte / sa teinte | #8F5926 / #F4EEE9 → **5,04** | #FF9F43 / #504448 → **4,55** | #8F5926 / #F4EEE9 → **5,04** | #FF9F43 / #504448 → **4,55** |
| Erreur / panneau | #B8373A / #FFFFFF → **5,76** | #FF9B9E / #2F3349 → **6,17** | #B8373A / #FFFFFF → **5,76** | #FF9B9E / #2F3349 → **6,17** |
| Erreur / sa teinte | #B8373A / #F8EBEB → **4,96** | #FF9B9E / #504457 → **4,53** | #B8373A / #F8EBEB → **4,96** | #FF9B9E / #504457 → **4,53** |
| Pastille notifications | #FFFFFF / #B8373A → **5,76** | #1B1830 / #FF9B9E → **8,55** | #FFFFFF / #B8373A → **5,76** | #1B1830 / #FF9B9E → **8,55** |
| Étiquette (tag) / creux | #2F2B3D / #F0EFF2 → **11,95** | #E1DEF5 / #202334 → **11,82** | #2F2B3D / #F0EFF2 → **11,95** | #E1DEF5 / #202334 → **11,82** |
| Filtre actif | #F8F7FA / #1B1830 → **16,13** | #25293C / #FFFFFF → **14,37** | #F8F7FA / #1B1830 → **16,13** | #25293C / #FFFFFF → **14,37** |
| Barre mobile : actif | #FFFFFF / #302D48 → **13,17** | #FFFFFF / #2B293C → **14,14** | #FFFFFF / #263339 → **13,00** | #FFFFFF / #242C33 → **14,16** |
| Encart offre : texte secondaire | #2F2B3D / #F4F3FD → **12,44** | #E1DEF5 / #404264 → **7,32** | #2F2B3D / #EEF5F5 → **12,40** | #E1DEF5 / #384657 → **7,32** |

Deux échecs trouvés puis corrigés pendant la recette : la pastille de notifications en sombre (blanc sur #FF9B9E = 2,01:1 → encre `on-error`, 6+:1) et le texte secondaire de l'encart offre en sombre (4,44:1 → texte normal, 7,32:1).

### Typographie — Poppins (OFL 1.1), déjà livrée par l'application

| Rôle | Taille / interligne | Graisse |
|---|---|---|
| Mot-symbole | 34 (rail) · 40 (inscription) · 26 (mobile) | 700, −0,035 em |
| Titre de vitrine (catalogue) | 42/50 (mobile 30/38) | 600, −0,03 em |
| Titre de page | 34/42 (mobile 26/34) | 600, −0,025 em |
| Chiffre du bandeau | 38/44 (1024 : 32, mobile 28) | 600, chiffres tabulaires |
| Titre de bannière | 30/38 (mobile 24/32) | 600 |
| Titre de section | 20/28 | 600 |
| Titre de ligne / carte | 15–16/22–24 | 600 |
| Corps | 14/22 (mobile 15) | 400 / 500 |
| Méta | 13/20 · 12/18 | 400 |

~~Chiffres tabulaires partout~~ **(révision 2 : faux avec Poppins, qui n'a pas de `tnum` ; voir DESIGN-SYSTEM.md §4)**. Libellés en casse de phrase, aucune capitale espacée.

### Espacements, rayons, élévation

- Espacements : grille de 4 px (4, 8, 12, 16, 20, 24, 32, 40, 48, 64). Page : 40 px (1024 : 28, mobile : 16). 40 px au-dessus d'un titre de section, 14 px en dessous.
- Rayons : 6 (étiquettes, focus) · 10 (boutons, champs, éléments du rail) · 14 (panneaux, tuiles) · 20 (bandeau, bannière, fiche d'inscription) · pilule (puces de filtre, avatars, points).
- Élévation clair : e1 = `0 1px 2px rgba(27,24,48,.05)` + filet 1 px ; e2 = `0 12px 32px -18px rgba(27,24,48,.28)` + filet. Sombre : pas d'ombre au repos, la profondeur vient des marches de surface (creux < canevas < panneau) et d'un filet ; e2 = ombre noire décalée + filet.
- Focus : anneau 2 px de la primaire, décalé de 2 px ; sur l'encre, anneau dans l'accent clair. Lien d'évitement « Aller au contenu ». Cibles ≥ 44 px (rail, boutons, barre mobile 56 px).

## Correspondance avec le moteur de thème

| Maquette | `palette.js` | Effet d'un changement de marque en Plateforme |
|---|---|---|
| `--primary`, `--primary-hover`, `--on-primary` | `primary`, `primary-darken-1`, `on-primary` (`readablePrimary`) | bouton principal, liens, repère « Maintenant », jauge, focus |
| `--rail` (rail, bandeau, bannière, panneau d'inscription, barre mobile) | `contrast` | toute l'encre suit la marque |
| `--rail-accent` (point Modules, label de bannière, monogramme du rail) | `primary` du mode **sombre** de la même marque | nuance lisible sur l'encre, ≥ 4,5:1 |
| `--canvas`, `--panel`, `--text` | `background`, `surface`, `on-surface` | surcharges avancées par mode déjà prévues |
| `--inset`, `--line`, `--muted`, teintes | à ajouter : dérivés purs (`mix` / `ensureContrast`) | à intégrer dans `buildPalette` et dans `paletteChecks` (paires listées ci-dessus) |
| États | `statusColor()` | inchangés |

Implémentation : une couche `.lz-one` (ou le thème validé) qui lit ces variables, `BrandLogo.vue` pour le mot-symbole (texte, puis tracé SVG plus tard), aucun changement dans `@core/` ou `@layouts/` ; rail, barre haute et barre mobile passent par les composants de layout existants (BMAD-UI-001).

## Ce qui est futur ou illustratif

- **Futur** : Mobilic, Geotab, Amazon Logistics (« À venir ») ; JobDomain Restauration / Coiffure / Location ; l'onglet « Nouveautés » (contenu à définir) ; le mot-symbole en tracé vectoriel dessiné.
- **Illustratif** : 14,99 € HT/mois et « Sur devis » ; « Offre Pro » ; tous les chiffres, noms, SIRET.
- **Non montré** : états vide / chargement / erreur des listes, limite atteinte à l'endroit du blocage, fiche d'un module, étapes suivantes de l'inscription, Mes modules et inscription en sombre à 1024/390.

## Critique indépendante

Relecture des captures section par section, contre les croquis, les anti-motifs demandés et les références de compétences lues (`impeccable` : mode-operate, mode-persuade, craft-floor ; `unslop` : signs ; `ui-ux-pro-max` : quick-reference §1, 2, 9 ; `taste-skill` : cards, copy). Les scripts de ces compétences ne sont pas installés : **aucune porte automatique de compétence n'a été exécutée**.

### Corrigé pendant le travail

- Rail coupé à la hauteur de l'écran en capture pleine page → contenu du rail collant à l'intérieur d'un fond qui s'étire.
- Double point (point d'en-tête + point du statut) sur chaque priorité → un seul point, le mot porte le statut.
- Encart offre cassé à 1024 (étiquette en bas, vide en haut) → bande à deux colonnes.
- Barre mobile collante rendue au milieu de la capture → rendue en fin de page + capture « premier écran » séparée.
- Lignes de priorité écrasées à 390 par la colonne du bouton → statut et bouton sur une même ligne sous le titre.
- Étiquette « Ressources humaines » sur deux lignes, filtres qui écrasaient le titre à 1024, cartes « À venir » trop hautes sur mobile, capacité tronquée sur mobile → corrigés.
- Moyeu illisible sur téléphone (libellés à ~8 px) → masqué sous 760 px (décoratif ; le texte de la bannière porte l'information).
- Fond de l'encadré « à configurer » en teinte d'alerte qui virait au beige → panneau neutre, l'état porte la couleur.
- Lien de la bannière vers des intégrations toutes « À venir » → recommandation d'un module réel.
- Titre « Votre journée » en double sur l'espace collaborateur → « Votre service ».
- Deux échecs de contraste en sombre (voir plus haut).

### Écarts assumés avec les règles des compétences (la décision du propriétaire prime)

- « Bonjour, Nicolas. » est un titre de salutation (signe relevé par unslop) : gardé car il est dans le croquis retenu ; il est suivi d'un sous-titre factuel daté.
- Le bandeau de 4 chiffres ressemble au « gabarit chiffre-vedette » refusé par impeccable : gardé (croquis), rendu utile (chaque chiffre est un lien avec contexte, aucun mini-graphique).
- « Votre journée », « Leezr vous accompagne », « Sélection pour votre activité » : le croquis les met en capitales espacées (sur-titres, bannis par impeccable) ; ici en casse de phrase, et « Votre journée » est le vrai titre de la zone.
- L'encre du rail est très proche d'un violet profond : c'est la marque (#5D50E6) assombrie par le moteur, pas un aplat violet décoratif ; aucun dégradé.

### Ce qui reste faible ou à trancher

- **Police** : Poppins est géométrique et large ; les croquis évoquent plutôt une grotesque type Inter. Seule une police OFL est disponible localement sans réseau et elle est déjà la police de l'application (`--lzr-font-family`). Un essai avec Inter (OFL) mériterait une comparaison avant la généralisation.
- Le canevas clair du moteur (#F8F7FA) sépare peu les panneaux blancs : la hiérarchie repose sur le filet et l'ombre e1. Un canevas un cran plus soutenu (#F3F2F7) est à essayer, à valider avec le moteur.
- Les teintes d'identité des modules (bleu, vert, violet, sarcelle, ambre) sont choisies dans la famille des états : à formaliser comme tokens `module-*` si le principe est retenu.
- La sélection du catalogue suppose un service de recommandation par faits (JobDomain + données de l'entreprise) qui n'existe pas encore sous cette forme.
- Les états vide / chargement / erreur, la limite atteinte et le mode sombre de Mes modules et de l'inscription mobile ne sont pas dessinés.
- La validation sur l'iPhone réel du propriétaire reste à faire ; les rendus 390 sont des émulations Chrome.
- axe n'a pas été passé (non installé) ; seul le contrôle maison de contraste du texte l'a été.

## Licences

- **Poppins** — SIL Open Font License 1.1, © 2020 The Poppins Project Authors (`resources/fonts/poppins/LICENSE.md`), déjà livrée par l'application ; utilisée en `@font-face` local, aucun téléchargement.
- **Icônes Tabler** — MIT, lues dans `node_modules/@iconify-json/tabler` (le jeu déjà utilisé par l'application) et intégrées en SVG en ligne.
- Aucun logo de tiers reproduit (monogrammes neutres).
