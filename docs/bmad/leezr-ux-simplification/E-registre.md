# E — Registre des problèmes UX

## Gravité

| Niveau | Définition |
|---|---|
| **P1** | Induit une mauvaise décision, une erreur, ou bloque un usage quotidien |
| **P2** | Coûte du temps chaque jour, ou crée une confusion durable |
| **P3** | Gêne, incohérence, finition |

Preuves : `captures/`, `traces/` du présent dossier.

## Registre

| ID | Grav. | Problème | Preuve | Cause | Proposition | Lot |
|---|---|---|---|---|---|---|
| UX-01 | **P1** | Le remplacement propose **le titulaire absent comme premier candidat** « Disponible » ; le serveur refuse ensuite | `j05-end.jpg`, `jmore.json` | la liste des candidats n'exclut pas le titulaire côté lecture ; seul l'enregistrement le refuse | exclure le titulaire de la liste ; trier par adéquation ; test de non-régression | U0 |
| UX-02 | **P1** | Le salarié a 4 entrées qui se recouvrent (Accueil « Moi », Temps & pointages, Mon espace, Mon activité). « Temps & pointages » est une **page de manager** : champ « Employé », « vos employés », « Générer une feuille de temps » | `salarie_*`, `mobile-salarie_*`, `ux-text.json` | entrée de module partagée entre gestion et libre-service, filtrée par permission seulement | espace salarié dédié (C) ; page Temps réservée à la gestion | U2, U8 |
| UX-03 | **P1** | « À traiter » existe à 5 endroits avec **5 compteurs différents** (31, 11, 11, 61, 4) | `owner_home.jpg`, `owner_company_workforce_cockpit.jpg`, `ux-text.json` | chaque écran agrège ses propres sources | boîte unique « À décider » et un seul read-model de compteurs | U1 |
| UX-04 | **P1** | Feuilles de temps : **aucune approbation groupée**. 4 clics par feuille, 53 brouillons sur la période ; au moins 220 actions par mois pour 55 personnes | `jall 09`, `routes/company.php` (approve par id seulement) | la conception était une feuille à la fois | approbation groupée des feuilles sans anomalie + panneau pour les exceptions | U4 |
| UX-05 | **P1** | Pré-paie : la ligne « manquant » demande d'aller approuver dans Temps, mais **la seule action en ligne est « Exclure »**. Les actions techniques sont au niveau de l'action principale | `j10-end.jpg` | écran de contrôle, pas de guidage | écran à étapes ; corrections en panneau ; Exclure en dernier, avec preuve | U5 |
| UX-06 | P2 | 3 niveaux de navigation (menu › barre d'espace › onglets). La barre répète le menu et mêle « Mon activité » (personnel) à la gestion | `owner_company_workforce_planning.jpg`, crawl | barre ajoutée pour unifier l'espace temps avant le regroupement du menu | supprimer la barre ; personnel via l'avatar | U2 |
| UX-07 | P2 | Accueil et Vue RH présentent les mêmes indicateurs et la même liste | captures Accueil / Vue RH | deux tableaux de bord construits à des lots différents | fusion (D § 1) | U1 |
| UX-08 | P2 | Les liens de décision mènent à une **liste**, pas à l'élément : pointage → Présences filtrées sur la date ; notification de justificatif → liste des dossiers | `jall 07b`, `RequestsInboxController.php:149`, `AbsenceFileService.php:331` | liens construits vers la page, sans identifiant | liens profonds vers le panneau de l'élément | U0 |
| UX-09 | P2 | Réglages dispersés : hub (13 entrées) + Modules (entrée de menu sous l'en-tête « Réglages ») + Types d'absence (onglet et hub) + Rôles (onglet Personnes, hub, fiche) + « Configurer les champs » / Catalogues / Informations demandées + « Préférences » des espaces temps + Paramètres RH (5 onglets) | `ux-text.json` settings/modules/leavecfg | chaque module a ajouté son point d'entrée | Réglages unique, Courant / Avancé (D § 7) | U7 |
| UX-10 | P2 | La fiche répète l'emploi et le suivi du temps dans 3 onglets, **avec deux libellés différents** (« Suivi journalier — personnalisé » / « Déclaration des heures — personnalisé ») ; elle confond poste, fonctions et activités exercées | `text-owner-person-*.jpg`, `ux-text.json` | ajouts successifs (L5, Lot 1, ADR-908) sans recomposition | en-tête de fiche + 4 onglets + historique (D § 2) | U3 |
| UX-11 | P2 | Permissions effectives en anglais brut sur une interface en français (« Leave request », « Timesheet view ») | fiche › Accès | libellés de permission non traduits sur cette vue | libellés du catalogue de permissions ; test invariant | U0 |
| UX-12 | P2 | Clé de traduction brute `presence.history` dans le panneau d'incident | `j08-end.jpg`, `PresenceIncidentDrawer.vue:290` | clé absente de `fr.json` / `en.json` | ajouter la clé ; test « aucune clé brute affichée » étendu au panneau | U0 |
| UX-13 | P2 | Vocabulaire technique : « Proposé par le module Workforce Payroll » ; « Finalité / Base juridique » pendant l'embauche ; « Politique « Déclaration » — exception individuelle · contrat horaire » ; « Basculer », « brut→net » | `j01-step2.jpg`, `j01-step3.jpg`, `j10-end.jpg` | le modèle interne est affiché tel quel | libellés métier ; GDPR déclaré une fois dans Réglages ; actions techniques dans ⋯ | U0, U1 |
| UX-14 | P2 | Planning surchargé : 451 boutons, 36 champs, 5 indicateurs, bande de conformité, palette de modèles, bande de couverture, **4 façons de créer**, **5 points de départ** pour préparer la semaine | crawl, `jall 03` | accumulation des lots M6 / SP / ADR-904 | proposition pré-remplie, calques, création depuis la cellule (D § 3) | U6 |
| UX-15 | P2 | Personnes : « À traiter 61 », « 60 dossiers incomplets », « Compléter le dossier » sur chaque ligne. Le signal est saturé | `owner_company_people.jpg` | complétude = tous les champs du catalogue, même facultatifs pour l'usage | complétude = ce qui bloque un usage (paie, contrat, conduite) ; « à compléter » trié par impact | U3 |
| UX-16 | P2 | Platform : onglets à 2 niveaux (Paramètres, Catalogue), doublon « Supervision » = « Santé système », Marchés à 3 niveaux sous Paramètres, règles et conventions éclatées entre Market › Règles et Référentiels Workforce | `jall 13`, crawl super-admin | ajouts par lot sans recomposition | navigation Platform (C) ; Marchés en entrée de premier niveau | U9 |
| UX-17 | P2 | Opérateur Platform non super-admin sans tableau de bord (gouvernance arrive sur Catalogue, support sur Communications) | crawl `pops`, `psupport` | tableau de bord réservé à `view_dashboard` | cockpit composé selon les permissions | U9 |
| UX-18 | P2 | Codes bruts visibles côté Platform (modules, permissions, rôles, événements, paramètres de référentiels : `employee_rate_bps`, `break_min`) | crawl super-admin (`raw`) | écran d'administration conçu pour le développeur | libellés ; clé technique repliée, réservée au super-admin | U9 |
| UX-19 | P2 | Catalogue de modules Company : 24 modules, compteurs « 7 activés · 15 inclus » qui ne s'additionnent pas avec les filtres ; une option « En préparation » visible ; après activation, les réglages sont ailleurs | `jmore 12`, `ux-text.json` modules | taxonomie commerciale exposée ; pas de lien retour | « Actifs / Disponibles / Sur devis / Bientôt » ; fin d'assistant « où retrouver les réglages » | U7 |
| UX-20 | P2 | Arabe proposé dans le sélecteur de langue alors que 583 clés sur 13 189 (4 %) sont traduites ; noms de langues en anglais (« French ») | `themeConfig.js`, `locales/ar.json` | reste du gabarit Vuexy | retirer l'arabe du sélecteur tant qu'il n'est pas traduit ; libellés « Français / English » | U0 |
| UX-21 | P2 | Liste des périodes de paie : « novembre · 0 employé · 52 anomalies · Vérifier & valider ». La période est obsolète et l'action proposée est fausse | `ux-text.json` payroll | aucun état « à recalculer » | état « à recalculer » quand les feuilles ou contrats changent après le calcul | U5 |
| UX-22 | P3 | « Nouvelle demande » et « Déclarer une absence » côte à côte | `jall 04b` | deux flux nés à des lots différents | un bouton « Absence » adaptatif | U4 |
| UX-23 | P3 | Bandeau « détection automatique inactive » répété sur Vue RH, Temps et chaque onglet d'Absences | captures | bandeau par page | une fois sur l'Accueil et dans le panneau concerné | U1 |
| UX-24 | P3 | « Mon activité » sur mobile : 3,8 hauteurs d'écran, 9 sections ; documents présents à deux endroits | `mobile-salarie_company_workforce_me.jpg` | page « tout-en-un » | espace salarié (D § 9) | U8 |
| UX-25 | P3 | « Communication & reporting » réunit annonces et un tableau de 13 colonnes sans lien | crawl | regroupement par défaut | séparer (C) | U2 |
| UX-26 | P3 | Embauche : « Ajouter une personne » propose 2 modes puis **change de page** (Embauches) ; 26 éléments à décider à l'étape 2 | `j01-*` | assistant posé sur la page Embauches | assistant dans le contexte de Personnes ; éléments proposés repliés par poste | U3 |
| UX-27 | P3 | Le panneau d'incident affiche « Pointé 08:00–16:00 · 09:00–16:00 · 08:00–16:00 » pour une seule journée ; motif obligatoire même pour une qualification standard | `j08-end.jpg` | concaténation des pointages ; motif libre obligatoire | une ligne par pointage ; motif pré-rempli selon la qualification | U4 |
| UX-28 | P3 | Accessibilité : il reste 2 infobulles vides dans `@layouts` (axe), et le contraste du planning est à reprendre (relevé R7) | `refonte/r7` | composant Vuexy | correction hors `@layouts` (surcharge de thème) ou décision | U6 |

## Qualité visuelle (section 7 de la mission)

| Aspect | Constat | Proposition |
|---|---|---|
| Hiérarchie | En-têtes cohérents (sur-titre, titre, sous-titre). Mais 2 à 3 boutons principaux de même poids (« Nouveau créneau » + « Préparer ma semaine » ; « Calculer brut→net » + « Recalculer ») | une seule action principale pleine par écran, les autres en tonal ou dans ⋯ |
| Densité | Planning et Personnes très denses ; Réglages et Paie bien aérés | présentation progressive (▸), calques |
| Cartes et tableaux | Indicateurs en tuiles partout (Accueil, Vue RH, Planning, Personnes, Temps) : 25 tuiles pour une même journée | au plus une rangée d'indicateurs par espace, et seulement ceux sur lesquels on agit |
| Formulaires | Bons (labels, obligatoires, motif conservé) ; certains font 26 éléments d'un coup (embauche, étape 2) | regroupement par catégorie, replié par défaut |
| Modales et tiroirs | Tiroir pour le détail, dialogue pour la confirmation : cohérent. Mais l'embauche change de page au milieu | garder le contexte |
| Alertes | Honnêtes mais répétées | une source, une fois |
| Mobile | Pas de défilement horizontal (R7). « Mon activité » est trop long | espace salarié |
| Mode sombre | Conforme (R7, 4 modes vérifiés) | — |
| Langues | Français complet (13 205 clés) ; anglais complet ; arabe à 4 % mais proposé | UX-20 |
