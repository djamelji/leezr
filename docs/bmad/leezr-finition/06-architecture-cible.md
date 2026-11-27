# 6 — Architecture UI/UX cible (Company, Employee, Platform)

> **Révision v2 (2026-11-27)** : ce document est complété ou remplacé par `v2/` (arbitrage ADR-914). En cas de différence, la v2 fait foi.

**Point de départ** : les besoins (§ 3) et les parcours (§ 4, § 5), pas les menus existants. Les propositions
antérieures (ADR-911 C, vague ADR-913) sont réévaluées ici et parfois abandonnées.

**Règles techniques inchangées**
- Les menus restent produits par les **manifestes** (`NavBuilder`, `NavGroupRegistry`).
- Les entrées sont filtrées par **module actif**, **permission effective** et **périmètre**.
- Toutes les anciennes adresses restent des **alias**.
- Le style de référence visuelle est le commit `3c6f217a`.

## 6.1 Analyse des écrans contestés

### « Vue RH » : pourquoi existe-t-elle ?
- **Ce qu'elle apporte réellement** (code `HrCockpitReadModel`) : la **journée en direct** de l'équipe.
  - prévus et présents, retards, absences présumées, pointages anormaux, avec le planning du jour personne par
    personne ;
  - des actions sur place : journée, incident, remplacement ;
  - le centre de décisions ;
  - « À surveiller » : échéances de contrat, période d'essai, avenants, signatures, documents, bulletins.
- **Qui l'utilise** : le responsable d'exploitation et la RH, plusieurs fois par jour. Le dirigeant la consulte.
- **Ce qui ne va pas** :
  - elle est **en concurrence avec l'Accueil** : même bande « Équipe aujourd'hui », même liste de décisions ;
  - son nom (« Vue RH ») ne dit pas le besoin (« ma journée ») ;
  - elle est rangée sous « Équipe » alors qu'elle sert le temps réel.
- **Décision proposée** : la Vue RH **devient l'Accueil** de quiconque gère du temps ou des personnes. Elle n'a plus
  d'entrée propre.
  - L'Accueil actuel garde sa forme (référence `3c6f217a`) pour le dirigeant sans fonction Workforce, ou pour un
    profil métier comme les expéditions.
  - Aucune nouvelle page n'est créée : l'Accueil compose les **blocs existants** (`DayBoard`, `WorkCenter`, `Watch`,
    `HomePrioritiesSection`, `WorkspaceHero`) selon les permissions.
  - Le bloc « Vue d'ensemble » (widgets personnalisables) reste en bas.

### « À décider » : faut-il une entrée de menu ?
- **Faits mesurés**
  - Les décisions comptent 109 éléments sur le clone pour le propriétaire.
  - La source unique est livrée (`DecisionInboxBuilder`), et les nombres concordent partout.
  - Le widget de l'Accueil montre les **familles** de décisions.
- **Besoin réel**
  - Traiter **en série** des dizaines d'éléments, avec un filtre par type.
  - Ce besoin justifie une **liste**, pas forcément une **entrée de menu**.
- **Décision proposée (DP-1, arbitrage)**
  - La liste devient l'**onglet « À décider »** de l'Accueil, avec son nombre dans l'onglet.
  - Le **badge** se reporte sur l'entrée « Accueil ».
  - Une entrée séparée disparaît.
  - Alternative : garder l'entrée (état actuel). Elle est plus visible, mais l'information est doublée.
  - Je recommande l'onglet, car l'Accueil est déjà l'endroit où l'on revient.

### « Absences » : où vivent-elles ?
Le scénario complet a été vérifié : demande, décision, impact sur le planning, remplacement, justificatif, solde, puis
pré-paie. Il couvre quatre gestes distincts.
1. **Décider d'une demande** (responsable) : dans « À décider ». Pas besoin d'aller dans Absences.
2. **Voir l'impact et couvrir** (exploitation) : dans le **Planning**, avec le calque absences et l'alerte « à couvrir
   ». Remplacer se fait depuis l'alerte. Le calendrier d'Absences fait **double emploi** avec ce calque.
3. **Traiter les dossiers** (RH) : justificatifs, prolongations, arrêts maladie, avec la file existante « Justificatifs &
   dossiers ». C'est un vrai travail de RH, qui **mérite sa page**.
4. **Soldes et types** : les soldes vont dans la fiche personne et dans Absences ; les **types** vont dans Réglages.

**Conclusion** : la page **Absences reste**, recentrée sur la RH (Dossiers et justificatifs, Demandes, Soldes). Le
calendrier devient un calque du Planning, et les types passent dans les Réglages. Le responsable d'exploitation n'en a
pas besoin dans son menu s'il n'a pas `leave_manage` ni `leave_view_all`.

### « Temps & pointages » et « Feuilles de temps »
- **Pointages** :
  - leur correction est un geste quotidien de l'exploitation, déjà ouvert depuis la journée de la personne ;
  - la **liste des pointages** sert à la recherche et au contrôle, donc à la RH et à la paie.
- **Feuilles de temps** : ce sont des objets de la **clôture du mois**. Les approuver se fait en lot ou dans « À décider
  ».
- **Décision proposée** : un espace **« Temps & paie »**, ouvert seulement à qui en a les droits, qui regroupe Pointages,
  Feuilles de temps et Périodes de paie. Cela supprime l'entrée « Préparation de la paie » isolée et la barre d'espace.
  Son onglet « Aujourd'hui » disparaît, puisque la journée est sur l'Accueil.
- **Le salarié n'y entre jamais.** Ses heures et ses feuilles sont dans son espace (concept validé dans la branche WIP,
  à reprendre).

### « Personnes », « Embauches », « Contrats », « Communication »
- **Personnes**
  - Un seul annuaire. « Embauches en cours » et « Partis » sont des **filtres** de l'annuaire, pas des onglets en plus
    (le WIP ajoutait une barre d'onglets : abandonné).
  - Le **registre des contrats** est une **vue** de l'annuaire (colonnes contrat), réservée aux droits sur les contrats.
- **Embauche** : une **action** (« Embaucher ») qui ouvre l'assistant sur place, pas une destination.
- **Communication & reporting** : deux métiers sans lien.
  - Les **annonces** deviennent une action de l'Accueil (« Publier une annonce ») et leur historique une section de
    Documents.
  - Le **reporting** tableau devient l'**export** de chaque domaine (déjà présent dans Temps et Absences).

### « Modules », « Facturation », « Journal », « Automatisations », « Intégrations »
Ce sont des actions **rares**, d'administration. Elles vont toutes dans **Réglages** (hub existant), chacune selon sa
permission :
- Fonctionnalités et abonnement (`modules.manage`, `billing.*`) ;
- Accès (rôles, journal) ;
- Automatisations ;
- Intégrations.

Elles quittent le menu principal (DP-2, déjà demandée : D-UX-2).

## 6.2 Navigation Company cible (gestion)
| Entrée | Contenu | Visible si | Pourquoi (besoin démontré) |
|---|---|---|---|
| **Accueil** [badge = décisions] | onglets : **Aujourd'hui** (journée de l'équipe, à couvrir, échéances) · **À décider** (liste unique) · **Indicateurs** (widgets) | toujours ; chaque bloc selon ses droits | les trois questions quotidiennes au même endroit (§ 3.3) |
| **Planning** | Semaine · Jour · Mois · Postes ; calques absences et couverture ; remplacer depuis l'alerte | `planning_view` | préparer et couvrir la semaine |
| **Personnes** | annuaire (filtres : embauches, partis) ; fiche ; vue Contrats (droit contrat) ; action Embaucher | `members.view` ou `workforce.view` | trouver une personne et tout ce qui la concerne |
| **Absences** | Dossiers & justificatifs · Demandes · Soldes | `leave_manage` ou `leave_view_all` | traitement RH des absences |
| **Temps & paie** | Pointages · Feuilles de temps · Périodes de paie (+ Régularisations) | `time_manage`, `timesheet_approve(_team)` ou `payroll_prepare` | clôture du mois |
| **Documents** | À vérifier · Entreprise · Collaborateurs · Signatures · Bulletins · Campagnes · Annonces | `documents.view` | gestion documentaire |
| **[Activité]** (ex. Expéditions) | écrans du métier | module actif et permission | le métier propre de l'activité |
| **Réglages** (hub) | Entreprise et établissements · Organisation · Accès et rôles · Temps de travail · Absences (types, règles) · Paie · Documents · Fonctionnalités et abonnement · Automatisations · Intégrations · Journal | au moins une entrée lisible | administration rare, recherche dans le hub |
| Avatar › **Mon espace** | bascule vers l'espace personnel | fiche salarié | séparer les deux espaces |

**Gain attendu, à mesurer après la phase A** :
- le menu passe de 17 entrées et 2 niveaux à 7 entrées au plus et 1 niveau, plus l'avatar ;
- la barre d'espace disparaît ;
- plus de groupes « Équipe » et « Planning & temps » qui ne servent qu'à ranger.

**Menus selon les permissions (exemples)**
- **Planning seul** : Accueil (Aujourd'hui) · Planning · Personnes (son équipe, lecture), et rien d'autre.
- **Paie en lecture** : Accueil · Temps & paie (préparer sans valider : le bouton Valider est absent, et le serveur
  répond 403) · Personnes.
- **RH sans paie** : Accueil · Personnes · Absences · Documents · Réglages (sections RH).
- **Salarié** : aucune de ces entrées ; seulement l'espace personnel (§ 6.3).

## 6.3 Espace personnel (Employee), téléphone d'abord
| Destination (navigation basse, 3 à 5 entrées) | Contenu | Condition |
|---|---|---|
| **Aujourd'hui** | l'action selon le mode : Pointer / Déclarer mes heures / Confirmer ma journée / Déclarer une prestation ; mon prochain créneau ; ce qui m'attend (pièce, signature, réponse) | toujours |
| **Planning** | mon planning, échanges de créneaux | module planning |
| **Absences** | demander, justifier, mes soldes | salarié et module absences ; jamais pour un indépendant |
| **Documents** | à fournir, à signer, reçus, bulletins | module documents |
| **Profil** ou **Gestion** | mon profil ; ou retour à l'espace de gestion pour qui gère aussi | — |

Sur ordinateur, les mêmes destinations apparaissent dans le menu latéral. La page de gestion « Temps & pointages »
n'est jamais servie à un salarié.

## 6.4 Platform cible
| Section | Entrées | Visible selon |
|---|---|---|
| **Cockpit** | Tableau de bord par permissions, avec une boîte « À traiter » Platform (même contrat `DecisionProvider`) | toute permission |
| **Clients** | Entreprises · Support & messages | `view_companies`, `manage_support` |
| **Offre** | Modules · Plans & prix · Activités | `manage_modules`, `manage_plans`, `manage_jobdomains` |
| **Réglementation** | Marchés & règles (premier niveau) · Conventions · Modèles de contrat · Référentiels | `manage_markets`, `review_market_rules_legal`… |
| **Finance** | Facturation, encaissements, rapprochement | `view_billing` / `manage_billing` |
| **Accès** | Opérateurs · Rôles · Journal | `manage_platform_users`, `manage_roles`, `view_audit_logs` |
| **Système** | Santé et tâches planifiées · Alertes · Sécurité · Automatisations · Temps réel · Paramètres | permissions système |

Le découpage de `manage_companies` (§ 11 et `../leezr-ux-simplification/wave2/U9-preparation.md`) est un prérequis de
la phase D.

## 6.5 Branche `wip/adr913-wave2` : à garder ou à abandonner (sans réintégration)
| Élément | Verdict | Raison |
|---|---|---|
| Aperçu de lot sans détection | **déjà repris** sur `dev` | correction de bug |
| Activités déduites des fonctions datées (`FunctionActivity`, test) | **à reprendre** (phase B) | décision D-UX-4, déjà prise |
| « Mes feuilles de temps » côté salarié (endpoint `/workforce/me/timesheets`, envoi) | **à reprendre** (phase C) | condition de la séparation Employee |
| Redirection du salarié hors de la page de gestion Temps | **à reprendre** (phase C) | idem |
| Registre des contrats réservé aux droits contrat (route et page) | **à reprendre** (phase A) | fuite fonctionnelle mesurée (§ 2.4) |
| « Personnaliser » l'Accueil sans le drapeau administratif | **à reprendre** (phase A) | permission effective |
| Catalogue de modules en familles disjointes | **à reprendre** (phase A, dans Réglages) | compteurs justes |
| Vocabulaire « Market » → pays / réglementation | **à reprendre** (phase A, nomenclature) | règle d'or Company |
| Éléments RGPD de l'embauche préremplis et repliés | **à reprendre** (phase B, assistant d'embauche) | — |
| Alerte « à couvrir » du Planning | **à reprendre avec revue visuelle** (phase B) | utile, rendu non validé |
| Barre de vues `PeopleViews` (Personnes / Embauches / Contrats) | **abandonné** | ajoute un niveau ; remplacé par des filtres |
| Espace `decide` dans le menu | **remplacé** par DP-1 | — |
| Navigation basse `EmployeeBottomNav` | **concept gardé, code à refaire** (phase C) | rendu et règles d'affichage à valider |
| Retrait de la barre d'espace, retrait des entrées Vue RH / Embauches / Contrats | **remplacé** par la navigation § 6.2 | à faire d'un seul tenant, avec recette visuelle |
| Entrées de hub « Horaires », « Suivi du temps », « Contrats », « Fonctionnalités » | **à reprendre** dans le hub phase A | — |
| 6 tests de navigation en échec dans la branche | — | preuve qu'elle n'était pas terminée |
