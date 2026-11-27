# A — Inventaire UI/UX actuel (mesuré le 2026-11-27)

Source : crawl réel du menu de 9 profils (`scenarios/ux-crawl.mjs` → `traces/ux-crawl-all.json`), textes des pages
(`traces/ux-text.json`), 63 captures `captures/<profil>_<page>.jpg`. Clone marqué `leezr_audit_ux1` (état actuel de
leezr + fixtures de recette), jamais leezr.test.

## 1. Volume

| Mesure | Valeur |
|---|---|
| Pages routables (hors sous-composants `_*.vue`) | 127, dont 28 sous `company/workforce` |
| Fichiers Vue de pages (sous-composants compris) | 391 |
| Entrées de menu — propriétaire Company | 15 (2 groupes dépliables + 7 entrées simples) |
| Onglets atteignables depuis ces 15 entrées | 31 (sur 2 niveaux) |
| Entrées de menu — super-admin Platform | 11 en 6 sections |
| Onglets atteignables — super-admin | 45 (sur 2 niveaux) |
| Boutons visibles sur la page Planning (propriétaire, 55 personnes) | 451, 36 champs, 1 208 mots |
| Boutons visibles sur Personnes | 82 |

## 2. Menus réellement servis par profil

| Profil | Accueil | Entrées | Contenu du menu |
|---|---|---|---|
| Propriétaire | /home | 15 | Accueil · **Équipe** (Vue RH, Personnes, Demandes & validations, Embauches, Communication & reporting, Contrats) · **Planning & temps** (Planning, Temps & pointages, Absences) · Documents · Préparation de la paie · Expéditions · Modules · Réglages |
| RH (sans paie) | /home | 11 | même structure sans paie ni modules |
| Gestionnaire de paie | /home | 2 | Accueil · Préparation de la paie |
| Manager | /home | 10 | Accueil · Équipe (5) · Planning & temps (3) · Réglages (1 carte) |
| Salarié (mode déclaration) | /home | 4 | Accueil · **Temps & pointages** · Mon espace · Mon activité |
| Indépendant | /home | 4 | identique au salarié |
| Opérateur Platform (gouvernance) | /platform/catalog/modules | 5 | Catalogue · Gestion des accès · Modèles de contrat · Référentiels Workforce · Paramètres — **pas de tableau de bord** |
| Support Platform | /platform/communications/support | 1 | Communications |
| Super-admin Platform | /platform/dashboard/overview | 11 | COCKPIT (Tableau de bord, Messagerie) · CLIENTS (Entreprises, Communications) · FINANCE (Facturation) · GOUVERNANCE (Catalogue, Gestion des accès, Modèles de contrat) · CONFIGURATION (Référentiels Workforce, Paramètres) · SYSTÈME (Opérations) |

Le menu est bien construit côté serveur (`NavBuilder` + `NavGroupRegistry`, manifestes des modules, permissions) :
**le mécanisme est sain, c'est le découpage qui est trop fin.**

## 3. Onglets et niveaux de navigation (Company, propriétaire)

| Page | Niveau 1 (menu) | Niveau 2 (barre d'espace) | Niveau 3 (onglets) |
|---|---|---|---|
| Planning | Planning & temps › Planning | Planning · Temps & pointages · Absences · Mon activité | Semaine · Jour · Postes · Mois |
| Temps | Planning & temps › Temps & pointages | idem | Aujourd'hui · Présences · Feuilles de temps |
| Absences | Planning & temps › Absences | idem | Demandes · Justificatifs & dossiers · Calendrier · Soldes · Types d'absence |
| Personnes | Équipe › Personnes | — | Personnes · Rôles & autorisations |
| Fiche collaborateur | (depuis Personnes) | — | Vue d'ensemble · Informations & emploi · Documents & contrats · Temps & absences · Accès & autorisations |
| Documents | Documents | — | À traiter · Entreprise · Collaborateurs · Signatures |
| Paie | Préparation de la paie | — | Périodes · Régularisations · Déclarations (DSN) |
| Paramètres RH | Réglages › Paramètres RH | — | Général · Temps de travail & pauses · Suivi du temps · Contrats de travail · Signature électronique |

**Constat principal** : la barre d'espace « Planning · Temps & pointages · Absences · Mon activité » répète exactement
le groupe de menu latéral. L'utilisateur voit le même choix deux fois, plus un troisième niveau d'onglets.
« Mon activité » (espace personnel) est mélangé à l'espace de gestion.

## 4. Platform (super-admin)

| Entrée | Onglets | Remarque |
|---|---|---|
| Tableau de bord | Vue d'ensemble · Activité · Parcours d'inscription | « Activité » affiche des codes bruts (`leave_request`, `employment_contract`) |
| Messagerie | Réception · Contenus envoyés · Délivrabilité | distinct de « Communications » (Support · Documentation) : deux entrées pour communiquer |
| Entreprises | Entreprises · Utilisateurs d'entreprise · Logs entreprises | 52 boutons, 11 colonnes |
| Facturation | 5 onglets | correct |
| Catalogue | Offre · Métiers · Données demandées · Modules (› Modules entreprise · Modules plateforme) · Plans | 2 niveaux ; clés brutes de modules et de permissions affichées |
| Gestion des accès | Utilisateurs · Rôles · Logs | clés de rôles brutes (`gov_mgr`, `support_only`) |
| Référentiels Workforce | Contrats & modèles · Pointage · Congés · Conventions · Compatibilités | **lecture seule** ; clés brutes (`working_days`, `break_min`, `employee_rate_bps`) |
| Paramètres | 5 groupes (Identité et apparence · Sécurité et disponibilité · Facturation et notifications · International · Fonctions avancées) **puis** sous-onglets (Général, Thème…, Marchés, Langues, Traductions, Taux de change) | **les Marchés sont à 3 niveaux de profondeur** |
| Opérations | Supervision · Sécurité · Consommation · Automatisations · Santé système · Temps réel · Alertes | « Supervision » et « Santé système » ouvrent la même page |

## 5. Doublons identifiés

| Information / action | Emplacements |
|---|---|
| Liste « à traiter » | Accueil (« À traiter », 7 sujets, **31** éléments) · Vue RH (« Centre de travail », **11**) · Demandes & validations (**11**) · Personnes (« À traiter : **61** ») · Temps › Aujourd'hui (« 4 feuilles à valider ») |
| Équipe du jour (attendus, présents, retards, absents, à corriger) | Accueil · Vue RH · Temps › Aujourd'hui · Planning (indicateurs) |
| Rôles et autorisations | Personnes › onglet · Réglages › Accès & sécurité · fiche › Accès & autorisations |
| Types d'absence | Absences › onglet · Réglages › Travail & RH |
| Champs demandés | Personnes › « Configurer les champs » · Réglages › Catalogues · Réglages › Informations & documents demandés |
| Types de documents | Réglages › Catalogues · Réglages › Documents › Types de documents · Documents › « Créer un type de document » |
| Contrats | Équipe › Contrats (registre) · fiche › Documents & contrats · Personnes (colonne) |
| Embauches | Équipe › Embauches · Personnes › « Intégrations en cours » · Ajouter une personne › Embauche complète (qui redirige vers Embauches) |
| Suivi du temps d'une personne | fiche › Vue d'ensemble (« Suivi journalier — personnalisé ») · fiche › Temps & absences (« Déclaration des heures — personnalisé ») — **deux libellés pour le même réglage** |
| Emploi (poste, service) | fiche › Vue d'ensemble · Informations & emploi · Temps & absences (« Modifier dans Emploi ») |
| Créer un créneau | Nouveau créneau · Préparer ma semaine (5 points de départ) · Création en lot · Modèles (palette) |
| Absence | Absences › « Nouvelle demande » · Absences › « Déclarer une absence » · Journée d'une personne |
| Documents du salarié | Mon espace › Mes documents · Mon activité › Documents reçus |
| Bandeau « la détection automatique ne s'exécute pas » | Vue RH · Temps · Absences (chaque onglet) |

## 6. Pages qui montrent sans permettre d'agir, ou agissent au mauvais endroit

- **Paie › période** : la ligne d'un salarié dit « Faites approuver puis verrouiller les feuilles de ces jours » ; la seule
  action en ligne est **« Exclure »**. La correction réelle se fait dans Temps. Le bouton le plus proche pousse vers la
  mauvaise décision.
- **Demandes › pointage à corriger › Ouvrir** : ouvre la liste Présences filtrée sur la date seulement ; il faut
  retrouver la ligne puis « Corriger ».
- **Notification de justificatif** : renvoie vers la liste des dossiers, pas vers le dossier.
- **Personnes** : 60 dossiers sur 61 « incomplets », « Prochaine étape : Compléter le dossier » sur chaque ligne.
  L'indicateur est saturé et ne guide plus.
- **Liste des périodes de paie** : novembre affiche « 0 employé · 52 anomalies · Vérifier & valider ». La période est
  obsolète (calculée avant les feuilles) et l'action proposée ne correspond pas.
- **Modules** : « Gestion de flotte » est affichée « Option · En préparation », avec seulement « Détails ».

## 7. Vocabulaire technique exposé au mauvais public

| Où | Texte | Public |
|---|---|---|
| Embauche, étape 2 | « Proposé par le module Workforce Payroll » | responsable RH |
| Embauche, étape 3 | « Finalité », « Base juridique déclarée » | manager qui embauche |
| Fiche › Accès | Permissions effectives : « Leave request », « Timesheet view », « Timesheet submit » | propriétaire (FR) |
| Incident de présence | clé brute `presence.history` | manager |
| Fiche › Temps | « Politique « Déclaration » — exception individuelle · contrat horaire » | RH |
| Paie › période | « Calculer brut→net », « Recalculer », « Simuler sur la période », « Basculer » côte à côte | gestionnaire de paie |
| Platform | clés de modules, permissions, rôles, événements d'audit, paramètres de référentiels | opérateur non technique |

## 8. Points forts à conserver

- Les permissions sont appliquées côté serveur et le menu vient des manifestes. On simplifie la présentation, jamais
  le contrôle.
- Le hub Réglages (recherche, sections, « Essentiel ») est la bonne forme. Il manque seulement d'exclusivité.
- « Demandes & validations » permet de valider en ligne. C'est le bon noyau d'une boîte de décision unique.
- « Déclarer une absence » couvre journée, plusieurs jours et heures (15 min) dans un seul formulaire.
- La correction d'un pointage exige un motif conservé : la conformité est visible sans être lourde.
- La file « Justificatifs & dossiers » (3 clics pour ouvrir un dossier, contre au moins 5 avant ADR-910).
- La checklist « Intégration du collaborateur » de la fiche (4/5) est un excellent guide progressif.
- Les bandeaux honnêtes (détection inactive, montants indicatifs) ; le lien d'évitement et la navigation au clavier.
