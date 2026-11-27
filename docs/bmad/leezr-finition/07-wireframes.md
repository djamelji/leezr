# 7 — Wireframes fonctionnels des écrans clés

> **Révision v2 (2026-11-27)** : ce document est complété ou remplacé par `v2/` (arbitrage ADR-914). En cas de différence, la v2 fait foi.

## Règles communes
- **Composants**
  - Uniquement des composants existants du projet (`AppPageHeader`, `AppStatStrip`, `VDataTableServer`,
    `AppSectionNavigation`, `AppAdaptiveDialog`, tiroirs `app-drawer`, `StatusChip`, cartes Vuexy) et des blocs déjà
    écrits.
  - Style et densité de la référence `3c6f217a`.
- **Une seule action principale pleine par écran.** Les actions secondaires sont tonales ; les actions rares sont
  rangées derrière ⋯.
- **États**
  - Chargement : `VSkeletonLoader` de la forme finale.
  - Vide : `AppEmptyState`, avec l'action qui fait sortir du vide.
  - Erreur : alerte avec « Réessayer », jamais de page blanche. Un 403 affiche `AppAccessState` (ADR-839), sans toast
    rouge.
- **Permissions** : un bloc sans droit **n'est pas rendu** et **n'appelle pas son API**. Le serveur refuse toujours.

---

## 7.1 Accueil, onglet « Aujourd'hui » (gestion)
```
┌ AppPageHeader : Bonjour Djamel · vendredi 27 · Leezr Logistics         [Ajouter ▾]  ┐
│ Onglets : Aujourd'hui · À décider (109) · Indicateurs                              │
├──────────────── WorkspaceHero (lg 8) ──────────────┬── À traiter (lg 4) ───────────┤
│ « 7 attendus, 1 en retard, 2 créneaux à couvrir.  │ Pointages à corriger      2 > │
│   109 décisions vous attendent. »                  │ Feuilles de temps        36 > │
│ [Couvrir les créneaux] (Préparer la semaine)       │ Présence                 71 > │
│                                                    │ Signatures en attente     8 > │
├──────────── Journée de l'équipe (DayBoard, lg 8) ──┼── À couvrir / À surveiller ───┤
│ filtres équipe et site · AppStatStrip (attendus,  │ ● Yanis · mar. 09:00 [Remplacer]
│ présents, retards, absences présumées…)            │ Échéances : fin de période    │
│ une ligne par personne : créneau, état, ⋯          │ d'essai, avenants…            │
└────────────────────────────────────────────────────┴───────────────────────────────┘
(Moi : prochain créneau et pointage, s'il y a une fiche salarié)
```
- **Objectif** : savoir en 10 secondes qui est là, quoi couvrir et quoi décider.
- **Données prioritaires** : couverture du jour, décisions, échéances proches.
- **Action principale** : « Couvrir les créneaux » s'il y en a ; sinon « Préparer la semaine ».
- **Mobile** : bandeau, puis À traiter, puis À couvrir, puis journée (liste) ; filtres dans un tiroir.
- **Droits** :
  - journée : `timesheet_view` ou `planning_view` (périmètre équipe ou société) ;
  - « À couvrir » : `planning_publish(_team)` ;
  - un dirigeant sans Workforce garde l'Accueil actuel (widgets).

## 7.2 Accueil, onglet « À décider »
- **Contenu** : la liste existante (`DecisionList`), filtrée par type depuis l'URL (`?type=`), avec un compteur unique.
- **Actions** : valider ou refuser sur place (le motif est demandé si la règle l'exige) ; ouvrir l'élément dans son
  panneau.
- **Mobile** : les actions passent sous chaque ligne. **Vide** : « Rien à décider ».

## 7.3 Planning
```
┌ Planning · semaine 48            [Nouveau créneau] (Préparer la semaine) ⋯ (Modèles, Lot, Exporter) ┐
│ Semaine · Jour · Mois · Postes        Calques : ☑ absences ☑ couverture ☐ conformité            │
│ ⚠ 2 créneaux à couvrir : Yanis mar. [Remplacer] · Marc jeu. [Remplacer]                         │
│ grille (WeekGrid existante) ; cellule vide → menu 2 entrées : Créer · Depuis un modèle           │
```
- **Supprimé** : le calendrier d'Absences, qui fait double emploi (devient le calque).
- **Remplacer** : tiroir existant ; les candidats ne comprennent jamais le titulaire.
- **Droits** : manage pour créer, publish pour publier ; une équipe seulement avec les variantes `_team`.

## 7.4 Personnes
```
┌ Personnes                               [Embaucher] (Inviter) ⋯ (Importer, Exporter) ┐
│ Recherche · filtres : Actifs · Embauches en cours · Partis · Équipe · Site · Contrat ▾ │
│ Vue : Liste | Contrats (droit contrat)                                                │
│ tableau (annuaire existant) ; ligne → aperçu ; « Ouvrir la fiche »                    │
```
- **Embaucher** : l'assistant s'ouvre **sur place** (tiroir), il ne change pas de page.
- **Vide** : « Ajoutez votre première personne ».

## 7.5 Fiche collaborateur
```
┌ En-tête : Avatar · Nom · statut (actif / embauche / parti)                                      ┐
│ Poste principal + fonctions datées · Contrat (type, heures, depuis) · Régime de travail ·       │
│ Mode de suivi (pointage, déclaration, forfait) « défini par : poste / exception »  · Accès (rôle)│
├ Onglets : Profil · Contrat & documents · Temps & absences · Accès · Historique                  ┤
```
- **Chaque information apparaît une seule fois** (en-tête, ou l'onglet qui la modifie).
- **Activités** : déduites des fonctions (lecture, avec leur source). La déclaration occasionnelle reste possible.
- **Droits** :
  - rémunération seulement avec `compensation_read` ;
  - documents confidentiels avec `documents.view_confidential` ;
  - permissions affichées avec `roles.view`.

## 7.6 Embauche (assistant, 4 étapes)
1. **Personne** : identité et e-mail.
2. **Poste et contrat** : préremplis par le poste.
3. **Dossier d'intégration** : pièces proposées par le poste. Protection des données préremplie et repliée.
4. **Résumé** : premier créneau proposé ; envoi.

Chaque étape valide côté serveur.

## 7.7 Absences (RH)
- **Vues** : Dossiers & justificatifs (première vue) · Demandes · Soldes.
- **Dossier** : panneau existant (`AbsenceFileDrawer`), avec ses actions :
  - demander une pièce, vérifier, refuser avec motif ;
  - prolonger (nouvelle date de fin, nouvelle pièce) ;
  - requalifier en arrêt maladie.
- **Bandeaux** : antivirus indisponible (honnête), échéances non planifiées (planificateur).

## 7.8 Temps & paie : Pointages
- **Tableau** filtré par jour, personne et statut. Ligne → dialogue de correction, avec motif obligatoire et journal.
- **Lien profond** : `?date&employee&entry` ouvre la correction de ce pointage.

## 7.9 Temps & paie : Feuilles de temps
- **Actions** :
  - « Valider les feuilles prêtes » : aperçu, puis confirmation (livré) ;
  - « Générer » ;
  - « Verrouiller pour la paie ».
- **Indicateurs** : bande d'état (brouillon, soumis, approuvé, verrouillé), qui filtre la liste.

## 7.10 Temps & paie : Période de paie
- **Mise en page** : page restaurée (`3c6f217a`).
- **Contenu** :
  - en-tête avec Calculer et Recalculer ;
  - bandeau « à recalculer » ;
  - Effectifs (correction par cause ; Exclure derrière ⋯) ;
  - Décisions sur les heures ;
  - Contrôle ;
  - Export avec ses conséquences.
- **Guidage** : une ligne « Prochaine action » existe déjà et suffit. Le stepper a été **rejeté** à la recette visuelle.

## 7.11 Réglages (hub)
- **Sections** : Entreprise & établissements · Organisation · Accès & rôles · Temps de travail · Absences · Paie ·
  Documents · Fonctionnalités & abonnement · Automatisations · Intégrations · Journal.
- **Navigation** : recherche ; « Avancé » replié.
- **Droits** : chaque entrée selon sa permission ; une section vide n'existe pas.

## 7.12 Espace salarié (téléphone)
```
┌ Aujourd'hui ─────────────────────────────┐
│ Mar. 27 · 08:45–17:30 Entrepôt           │
│ [ Pointer l'arrivée ]  (selon le mode)   │
│ À faire : 1 pièce à fournir · 1 signature│
├──────────────────────────────────────────┤
│ Aujourd'hui · Planning · Absences · Docs · Profil │  ← navigation basse
```
- **Selon le mode** : déclaration → « Déclarer ma journée » ; forfait → « Confirmer ma journée » ; indépendant →
  « Déclarer une prestation ».

## 7.13 Tableau de bord Platform
- **Contenu** : composé selon les permissions.
  - Support : file de tickets.
  - Gouvernance : règles à relire, modules en préparation.
  - Finance : impayés, MRR.
  - Système : tâches en échec.
- **À traiter** : boîte unique, même contrat `DecisionProvider`.
- **Vide** : « Rien à traiter dans votre périmètre ».

## 7.14 Platform : Entreprises, Modules, Marchés
- **Entreprise** : fiche avec onglets Général · Abonnement · Modules · Utilisateurs · Mise en service · Journal ; chaque
  action derrière sa permission découpée (DP-5).
- **Marchés** : entrée de premier niveau ; un pays ouvre Général · Règles & conventions · Jours fériés · Langues ; la
  relecture juridique est visible et nominative.
