# v2 / 1 — Architecture de navigation corrigée

Ce document **remplace** les § 6.1, 6.2 et 6.3 de la v1 là où ils diffèrent. Les § 6.4 (Platform) et 6.5 (tri du WIP)
restent valables avec les réserves indiquées.

## 1.0 Règles qui ne changent pas
- Les menus sont produits par les **manifestes des modules** et leurs **groupes fonctionnels** (`NavBuilder`,
  `NavGroupRegistry`). Aucune navigation n'est écrite à la main dans une page.
- Une entrée apparaît si trois conditions sont réunies :
  - le **module est actif** ;
  - la personne détient la **permission effective** de l'**action principale** de la page (pas une permission voisine) ;
  - le **périmètre** n'est pas vide.

  Le propriétaire garde son exception explicite. Aucun autre profil n'en hérite, et le drapeau « administratif » n'ouvre
  aucun écran.
- Toute ancienne adresse reste un **alias** qui mène au nouvel emplacement. Aucune réponse 403 nouvelle n'apparaît.
- **Référence graphique** : `3c6f217a`.
  - Aucune page n'est redessinée pour changer de place.
  - Aucun élément rejeté lors de la refonte précédente n'est réintroduit : stepper de pré-paie, barre de vues
    Personnes, onglets imposés sur l'Accueil.
- **Côté Company, aucun terme interne n'est affiché** : ni Market, ni JobDomain, ni preset, ni clé de règle.
  - « Activité » et « Pays et réglementation » remplacent ces termes là où l'information est utile.
  - Sinon, l'information n'est pas montrée.

## 1.1 Critère retenu pour chaque écran
Un écran existe s'il répond à **une** question d'un persona (v1, § 3), et si aucune autre page ne pose cette question
**avec les mêmes droits**.
- **Une route ne suffit pas** à justifier une page.
- **Un widget ne justifie pas** une page.
- **Une page collective est gardée** quand elle sert un travail en série ou un contrôle que la vue individuelle ne permet
  pas (registre, file, liste à valider).

> Ce qui change par rapport à la v1 : l'objectif chiffré « 7 entrées au plus » est **retiré**. Le menu n'est pas jugé à son
> nombre d'entrées mais sur quatre points : aucune entrée en double, aucune barre qui répète le menu, aucune entrée
> ouverte par une permission voisine, aucun terme interne.

## 1.2 Accueil et décisions (DP-1 tranché)
- **L'Accueil garde sa forme `3c6f217a`** :
  - le bandeau de situation ;
  - le **widget des décisions**, qui montre chaque famille avec son nombre (`HomePrioritiesSection`, alimenté par la
    source unique `DecisionInboxBuilder`) ;
  - la bande « Équipe aujourd'hui » ;
  - les widgets personnalisables.
- **On décide depuis le widget**. Chaque famille est un lien direct vers la **liste détaillée filtrée sur ce type**
  (`company-workforce-requests?type=…`, déjà en place : `HomePrioritiesSection.vue:43`). On y décide sur place ou par lot,
  puis on revient.
- La liste détaillée **reste une page** : elle sert la décision en série, ce qu'un widget ne fait pas. Elle **n'a plus
  d'entrée de menu**, et l'Accueil n'a **pas d'onglet**. L'adresse actuelle est conservée.
- **Le compteur global** reste visible dans le widget.
  - Proposition, réversible et sans incidence sur le reste : le badge passe sur l'entrée « Accueil », pour qu'une
    décision reste visible depuis une autre page.
  - Si vous préférez, aucun badge.
- **Ce que l'Accueil ne fait pas** : ce n'est pas un tableau de bord d'exploitation. Le suivi en direct de la journée
  (présences, retards, pointages anormaux) va dans le Planning (§ 1.3). L'Accueil en montre le résumé et un lien.

## 1.3 Planning : l'espace de gestion du travail
Le Planning devient **le lieu unique** où l'on voit et traite tout ce qu'une absence ou un aléa change dans le travail :

| Ce qu'une absence change | Où on le voit dans le Planning | Action sur place |
|---|---|---|
| Créneaux planifiés | les créneaux de la personne passent « à couvrir » | ouvrir le créneau |
| Disponibilité | calque **Disponibilités** (absences approuvées ou demandées, indisponibilités déclarées) | — |
| Remplacements | alerte « à couvrir » sur le créneau et dans la vue Aujourd'hui | **Remplacer**, avec les seuls candidats valides (livré) |
| Couverture | calque **Couverture** (besoin et affectés, par poste) | ajuster |
| Présences | vue **Aujourd'hui** : prévu et réel, retards, absences présumées, pointages anormaux (c'est le contenu « journée » de la Vue RH actuelle) | qualifier un incident, ouvrir la journée de la personne |
| Feuilles de temps | dans le panneau de la personne : l'état de sa feuille de la semaine (à régénérer, bloquée, soumise) | lien profond vers **cette** feuille (Temps) |

**Vues du Planning** :
- **Aujourd'hui** (nouvelle vue, faite à partir des blocs existants `DayBoard` et `WorkCenter`) ;
- Semaine, Jour, Mois et Postes (existantes).

Les calques Absences, Disponibilités et Couverture se superposent à toutes les vues.

**Conséquences**
- La **Vue RH** n'a plus d'entrée propre.
  - Sa journée devient Planning › Aujourd'hui.
  - Ses décisions sont dans le widget de l'Accueil.
  - Ses échéances (« À surveiller » : contrats, essais, signatures, documents) vont dans le widget de l'Accueil ou dans
    Personnes, selon les droits.
  - L'adresse actuelle devient un alias vers Planning › Aujourd'hui.
- La barre d'espace « Planning · Temps · Absences · Mon activité » disparaît : elle répétait le menu.
- **Visibilité** : `planning_view`. La vue Aujourd'hui demande en plus `timesheet_view` ou le droit de qualifier la
  présence. Le périmètre (son équipe ou toute la société) est celui de `WorkforceAccess`.

## 1.4 Absences : pourquoi une entrée indépendante reste justifiée
Cette entrée est réservée à la RH qui détient `leave_manage` ou `leave_view_all`.

| Argument | Fait |
|---|---|
| **Persona distinct** | La RH traite des dossiers (arrêts, justificatifs, prolongations, autorisations, accidents du travail) et des soldes. Ce travail n'est pas de la planification, et la RH n'a pas forcément `planning_view`. |
| **Confidentialité** | Les justificatifs médicaux ne doivent pas apparaître dans l'espace d'exploitation. Le Planning ne montre qu'« absent » ou « à couvrir », sans motif : c'est la projection sans motif, déjà prouvée (`lot3-complement` D). |
| **Travail en série** | La file « Justificatifs & dossiers » (à vérifier, en retard, refusés) et les ajustements de soldes ont besoin d'une liste collective. |
| **Gestionnaire non concerné** | Le responsable d'exploitation qui n'a que `leave_approve` **n'a pas cette entrée**. Il décide depuis le widget de l'Accueil (ou depuis la demande ouverte dans le Planning) et voit l'effet dans le Planning. Il ne change pas de module. |

**Contenu** :
- Justificatifs & dossiers (première vue) ;
- Demandes (toutes, avec filtres) ;
- Soldes et ajustements ;
- Calendrier collectif.

Le calendrier collectif est **la même projection** que le calque du Planning (un seul composant, aucune double
implémentation). Il reste dans Absences parce qu'une RH sans `planning_view` en a besoin.

**Les types d'absence et leurs politiques** sortent de l'onglet Configuration et vont dans Administration › Organisation
du travail (§ 1.7). FA-32 y est traité : la confirmation des politiques proposées est rendue visible.

**Alternative écartée** : faire d'Absences un onglet du Planning. Cela obligerait la RH à détenir `planning_view`, et
placerait des pièces confidentielles dans l'espace d'exploitation.

## 1.5 Temps et paie : deux espaces séparés, reliés par les données
| | **Temps** | **Paie** |
|---|---|---|
| Persona | responsable d'exploitation (son équipe), RH, paie en lecture | gestionnaire de paie, interne ou cabinet |
| Rythme | quotidien ou hebdomadaire | mensuel, 2 à 3 jours |
| Contenu | **Pointages** (recherche, correction motivée et tracée) · **Feuilles de temps** (validation unitaire et groupée, refus motivés) · exports de temps | **Périodes de paie** (population, heures à décider, validation à quatre yeux, export, export partiel), régularisations |
| Données confidentielles | aucune rémunération | rémunérations (`compensation_read`), montants |
| Ouvert par | `time_manage`, `timesheet_approve(_team)` ou `timesheet_view_all` | `payroll_prepare`, `payroll_validate` ou `payroll_export` |
| Salarié | **jamais** : il a ses heures et ses feuilles dans son espace (§ 1.8) | **jamais** : il a ses bulletins dans Documents |

**Le lien direct est déjà en place côté données, et il est gardé.**
- Les feuilles verrouillées alimentent la population de la période.
- La modification d'un contrat fait passer la période « à recalculer » : c'est le bandeau livré, lu au moment de
  l'affichage.
- Depuis une période, chaque cause d'écart ouvre **la** feuille ou **le** pointage concerné (lien profond vers Temps).
- Un manager qui valide les feuilles de son équipe ne voit jamais un montant.

**Conséquence** : l'entrée « Préparation de la paie » est renommée **« Paie »**, elle reste à part et garde la page
restaurée. Le regroupement « Temps & paie » proposé en v1 est **abandonné**.

## 1.6 Personnes, embauches, contrats, annonces
| Entrée | Responsabilité démontrée | Visible si | Décision par rapport à la v1 |
|---|---|---|---|
| **Personnes** | trouver une personne et tout ce qui la concerne (fiche unique) ; action « Ajouter » et « Embaucher » | `members.view` ou `workforce.view` (son périmètre) | inchangée |
| **Embauches** | file de travail en série (à lancer, en attente du candidat, à vérifier, à finaliser), avec l'avancement | `workforce.manage` | **gardée** : un filtre de l'annuaire ne montre ni les étapes ni l'avancement. La v1 la supprimait. |
| **Contrats** | registre collectif : échéances, renouvellements, signatures en cours, fins de contrat | permission **contrat** (`workforce.contracts`) et non plus `workforce.view` (FA-06) | **gardé** et restreint. La v1 en faisait une vue de l'annuaire. |
| **Annonces** | publier une annonce et suivre sa lecture | `announcements_manage` | séparée du « reporting », qui devient l'export de chaque domaine (FA-20) |

## 1.7 Administration : distinguer au lieu d'entasser
L'entrée unique « Réglages » devient le **groupe fonctionnel « Administration »**.
- Chaque entrée a une responsabilité et une permission propres.
- Une entrée sans droit n'apparaît pas.
- Un groupe sans entrée disparaît.

| Entrée du groupe Administration | Catégorie demandée | Contenu | Ouverte par |
|---|---|---|---|
| **Entreprise** | paramètres courants | identité, coordonnées, établissements, langue, logo | `settings.view` / `settings.manage` |
| **Organisation du travail** | paramètres organisationnels | services, postes et exigences, temps de travail et convention, politiques de suivi du temps, types d'absence et leurs politiques, prestations, paramètres de paie, types de documents | permission de réglage du domaine (voir **DP-4**, ouverte) |
| **Accès et rôles** | paramètres organisationnels (sécurité) | membres et invitations, rôles par capacités, droits en attente, journal d'activité | `members.*`, `roles.*`, journal : `audit.view` |
| **Fonctionnalités** | fonctionnalités disponibles | catalogue en familles disjointes, dépendances, « où régler » | `modules.manage` |
| **Abonnement et factures** | abonnement | offre, factures Leezr, moyen de paiement | `billing.*` |
| **Configuration avancée** | configuration avancée réellement accessible à la Company | automatisations, intégrations (comptes de service, webhooks) | module actif **et** permission ; **masquée tant qu'aucun usage de bout en bout n'est prouvé** (§ 5 et 8) |

**Ce qui ne figure jamais côté Company** : l'exploitation technique.
- Santé de l'antivirus et des tâches planifiées, files, temps réel, journaux bruts, clés de règle.
- Tout cela relève de **Platform › Système**.
- La Company voit seulement la **conséquence métier**. Exemple : « 3 pièces en attente de vérification de sécurité » au
  lieu de « scanner absent ». Le bandeau d'état de l'antivirus dans la file Absences (`absence-queue-scanner`) est
  revu dans ce sens en phase A.

**Où chaque réglage se trouve.** Chaque réglage a **un seul** emplacement canonique, dans Administration. Depuis
l'espace métier, l'icône de réglage de l'en-tête mène à cet emplacement : par exemple, le Planning mène à Organisation du
travail › Temps de travail.

> **DP-2** (ouverte, § 3) porte justement sur le rangement de Modules, Abonnement, Journal, Automatisations et
> Intégrations.
> - La structure ci-dessus correspond à votre cadrage du § 1, qui refuse un Réglages fourre-tout.
> - Elle ne correspond exactement à **aucune** des deux options rédigées en v1 : « dans Réglages » ou « entrées
>   principales ».
> - Je la présente comme ma recommandation et ne la tiens pas pour décidée. La décision DP-2 reste à prendre telle
>   qu'elle a été formulée.

## 1.8 Navigation Company complète, par groupe fonctionnel
| Groupe (registre) | Entrée | Module | Visible si |
|---|---|---|---|
| — | **Accueil** [badge des décisions : proposition § 1.2] | cœur | toujours |
| Travail | **Planning** (Aujourd'hui · Semaine · Jour · Mois · Postes ; calques) | planning | `planning_view` |
| Travail | **Temps** (Pointages · Feuilles de temps) | suivi du temps | § 1.5 |
| Travail | **Absences** (Dossiers · Demandes · Soldes · Calendrier) | absences | `leave_manage` ou `leave_view_all` |
| Personnes | **Personnes** · **Embauches** · **Contrats** · **Annonces** | workforce, embauche, contrats, communication | § 1.6 |
| — | **Paie** | paie | § 1.5 |
| — | **Documents** | documents | `documents.view` |
| — | **[Activité]**, par exemple Expéditions | module métier | permission du module |
| Administration | Entreprise · Organisation du travail · Accès et rôles · Fonctionnalités · Abonnement et factures · [Configuration avancée] | cœur et modules | § 1.7 |
| (avatar) | **Mon espace** | cœur | la personne a une fiche |

**Retirés du menu (l'adresse reste un alias)**
- Vue RH : alias vers Planning › Aujourd'hui.
- À décider : la liste n'est plus atteinte que depuis le widget.
- Communication & reporting : remplacé par Annonces, et le reporting par l'export de chaque domaine.
- Modules : remplacé par Administration › Fonctionnalités.
- Réglages : remplacé par le groupe Administration.
- « Mon activité » dans le menu de gestion : remplacée par l'espace personnel.
- La barre d'espace.

**Menus obtenus (à vérifier par crawl en phase A)**
| Profil (permissions) | Menu |
|---|---|
| Propriétaire | Accueil · Travail (Planning, Temps, Absences) · Personnes (Personnes, Embauches, Contrats, Annonces) · Paie · Documents · Expéditions · Administration (6) |
| Planning seul (`workforce.view`, `planning_view`, `planning_manage`) | Accueil · Planning · Personnes (son périmètre). **Ni Contrats, ni Annonces, ni Administration** (selon DP-4) |
| Responsable d'équipe (planning, `leave_approve`, `timesheet_approve_team`) | Accueil (décisions de son équipe) · Planning · Temps (son équipe) · Personnes |
| RH sans paie | Accueil · Absences · Personnes, Embauches, Contrats · Documents · Administration › Organisation du travail |
| Paie en lecture (`payroll_prepare`, `timesheet_view`) | Accueil · Temps (lecture) · Paie (préparer : le bouton Valider est absent et le serveur répond 403) |
| Salarié | **aucune entrée de gestion** : il est dirigé vers l'espace personnel (§ 1.9) |

## 1.9 Espace personnel (Employee)
Sur téléphone, une navigation basse de 3 à 5 entrées, au style Vuexy. Sur ordinateur, le menu latéral reprend les
mêmes destinations.

| Destination | Contenu | Condition |
|---|---|---|
| **Aujourd'hui** | l'action du jour selon le mode de suivi (pointer, déclarer mes heures, confirmer ma journée, **déclarer une prestation**) ; mon prochain créneau ; ce qui m'attend (pièce, signature, réponse) | toujours |
| **Planning** | mon planning, échanges de créneaux | module planning |
| **Absences** | demander, justifier, prolonger (déclarer), mes soldes | salarié et module absences ; **jamais pour un indépendant** |
| **Documents** | à fournir, à signer, reçus, bulletins | module documents |
| **Moi** | mon profil, mes feuilles de temps (envoi), mes prestations ; « Espace de gestion » pour qui gère aussi | — |

**Règles**
- La page de gestion Temps n'est **jamais** servie à un salarié : redirection côté interface **et** refus côté serveur
  (FA-07).
- Pour FA-33, le statut « indépendant » propose directement le suivi « prestations ». Le réglage reste confirmé par la
  RH (phases B et C).

## 1.10 Platform
- La v1, § 6.4, reste valable, organisée par domaines : Cockpit, Clients, Offre, Réglementation, Finance, Accès, Système.
  - La santé des tâches planifiées et de l'antivirus vit dans Système (§ 1.7).
  - Chaque opérateur arrive sur un tableau de bord limité à ses permissions.
- Le **découpage de `manage_companies`** dépend de **DP-5** (ouverte, § 3). Sans décision, la phase D se limite aux
  menus et aux tableaux de bord.

## 1.11 Responsabilité de chaque page Company existante
Pour chaque page : sa responsabilité et son verdict.
- Les alias existants (pages de moins de 25 lignes qui redirigent) restent des alias.
- Les pages de laboratoire (`design-lab/*`, `dev-lab`) sont réservées au développement et restent hors navigation.

| Page actuelle | Responsabilité | Verdict |
|---|---|---|
| Accueil (`/home`) | ce qui demande mon attention | **garder** (forme `3c6f217a`) |
| `workforce/requests` | décider en série | **garder la page**, retirer l'entrée de menu |
| `workforce/cockpit` | journée en direct | **déplacer** vers Planning › Aujourd'hui (mêmes blocs) ; l'adresse devient un alias |
| `workforce/planning`, `time?tab=planning` | planifier, couvrir | **garder**, enrichir (§ 1.3) |
| `workforce/time/[[tab]]`, `time/[id]` | pointages, feuilles | **garder** sous Temps ; l'onglet « Aujourd'hui » devient un alias vers Planning |
| `workforce/leave/[[tab]]` | dossiers, demandes, soldes, calendrier | **garder** sous Absences ; la Configuration part vers Organisation du travail |
| `workforce/payroll/[[tab]]`, `payroll/[id]` | clôturer le mois | **garder** sous Paie (page restaurée) |
| `workforce/dsn/*` | DSN | **hors navigation** (DSN exclue, DP-7) ; aucune promesse |
| `workforce/hiring`, `hiring/[id]` | file d'embauche | **garder** (§ 1.6) |
| `workforce/onboarding` (assistant de mise en service RH) | configurer le temps de travail au démarrage | **garder**, comme étape de l'assistant d'Accueil, sans entrée propre |
| `workforce/contracts` | registre des contrats | **garder**, restreint au droit contrat |
| `workforce/communications` | annonces et reporting | **séparer** : Annonces gardées ; le reporting devient l'export de chaque domaine |
| `workforce/organization/[tab]`, `positions/[id]` | structure, postes et exigences | **garder** sous Organisation du travail |
| `workforce/requirements` | informations et documents demandés par poste | **garder** comme section de Postes (éditeur partagé) |
| `workforce/settings/[tab]` | Paramètres RH (temps, prestations…) | **garder** sous Organisation du travail |
| `workforce/referrals`, `my-referrals` | parrainage | **garder**, sans entrée principale (usage marginal) |
| `workforce/me` | mon activité | **intégrer** à l'espace personnel (Aujourd'hui et Moi) |
| `people/index`, `people/[personRef]/[[tab]]` | annuaire, fiche | **garder** |
| `people/roles`, `roles` | rôles | **garder** sous Accès et rôles |
| `catalogs/[tab]` | ce que la société peut collecter (champs, types de documents) | **garder** sous Organisation du travail |
| `documents/[tab]` | gestion documentaire | **garder** |
| `modules/index`, `modules/[key]` | fonctionnalités | **garder** sous Fonctionnalités |
| `billing/[tab]`, `billing/pay`, `billing/invoices/[id]` | abonnement Leezr | **garder** sous Abonnement et factures |
| `billing/consolidated-preview` | aperçu de la facturation V2 | **hors navigation** tant que la facturation V2 est désactivée par drapeau |
| `settings/index` | paramètres de l'entreprise | **garder** sous Entreprise |
| `audit/index` | journal d'activité | **garder** sous Accès et rôles |
| `workflows/*`, `integrations/index` | automatisations, intégrations | **masquer** jusqu'à la preuve d'usage (§ 1.7) |
| `support/*`, `notifications` | support, notifications | **garder**, depuis l'en-tête |
| `my-space/[tab]`, `profile/[tab]` | self-service | **fusionner** dans l'espace personnel (Moi) |
| `shipments/*`, `my-deliveries/*` | activité Logistique | **garder** |
| `module-unavailable`, `403` | états d'erreur | **garder** |
