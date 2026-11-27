# 11 — Matrice de traçabilité

Chaque besoin est relié à un parcours (§ 5), à un écran cible (§ 6, § 7), aux permissions qui l'ouvrent et aux tests qui
le prouvent :
- **existants** : verts sur la référence ;
- **à écrire** : dans la phase indiquée.

| Besoin | Parcours | Écran cible | Permissions (serveur) | Tests existants | Tests à écrire (phase) |
|---|---|---|---|---|---|
| Savoir qui est là et quoi couvrir | 8, 10 | Accueil › Aujourd'hui | `timesheet_view` / `planning_view` (+ périmètre) | `c3-workday`, `HrCockpit*` | composition de l'Accueil par profil (B) |
| Décider en série | 9, 12, 14, 15 | Accueil › À décider | droit de décision par type | `Adr912DecisionInboxTest`, `ux1-home` | onglet et badge (A) ; changement de société (F) |
| Couvrir une absence | 10 | Planning › alerte « à couvrir » | `planning_publish(_team)` | `WorkforceReplacementLot3Test`, `lot3-complement` | alerte « à couvrir » (B) |
| Préparer la semaine | 7 | Planning | `planning_manage` / `publish` | `m3-week-templates`, `lot1-drawers-publish` | préparation pré-remplie (B) |
| Embaucher sans changer de page | 4 | Personnes › Embaucher | `workforce.manage` | `files859` (3/5), `adr796` | assistant sur place (B) ; A-04 à lever |
| Une fiche lisible | 5, 6, 17 | Fiche | `workforce.view` (+ `compensation_read`, `view_confidential`) | `workforce-employee-file` | « chaque information une seule fois » (B) |
| Activités selon les fonctions | 6 | Fiche › en-tête | `workforce.manage` | test WIP `Adr913FunctionActivityTest` | reprise (B) |
| Traiter un dossier d'absence | 11, 12, 13 | Absences › Dossiers | `leave_manage` | `WfR3AbsenceFiles`, `m7-lot3-self-service` | prolongation de bout en bout (B) |
| Corriger un pointage | 14 | Temps & paie › Pointages (lien profond) | `time_manage` | `eb2-cockpit`, recette ADR-912 | — |
| Approuver les feuilles | 15 | Temps & paie › Feuilles | `timesheet_approve(_team)` | `Adr912TimesheetBatchTest`, `timesheet-workflow` | — |
| Clôturer la paie | 16, 17 | Temps & paie › Périodes | `payroll_prepare` / `validate` / `export` | `WfR11`, `payroll-workflow`, `payroll-c2` | exports spécialisés (G) |
| Prestations d'un indépendant | 18 | Espace personnel › Aujourd'hui ; Temps & paie | statut indépendant ; actes | `WfLot1Acts` | parcours navigateur (C) |
| Départ | 19 | Fiche › Fin de collaboration | `workforce.manage` | `eb4-lifecycle`, `adr772` | — |
| Activer une fonctionnalité | 2 | Réglages › Fonctionnalités | `modules.manage` | `company-module-toggle`, `module-dependency` | familles disjointes (A) |
| Créer un administrateur limité | 3 | Réglages › Accès | `roles.manage`, `members.invite` | `adr786-rbac-*`, matrice ADR-912 | crawl 12 profils après la phase A (A) |
| Espace salarié sur téléphone | 8, 9, 12, 18 | Espace personnel | `leave_request`, `timesheet_view` (soi) | `lot4c1-mobile`, `m7-lot3-self-service` | 4 modes de suivi, aucune page de gestion (C) |
| Opérateur Platform limité | 20 | Platform › Cockpit | permissions Platform découpées | `platform-rbac-workflow` | tableau de bord par profil ; découpage `manage_companies` (D) |
| Exécution réelle des automatismes | 8, 12 | Platform › Système › Tâches | `view_system_health` | `PresenceDetectionHealth*` | dernière exécution < 24 h par environnement (E) |
| Dépôt sûr de pièces | 4, 12 | — | — | quarantaine fail-closed (796.1) | EICAR et pièce saine sur DEV (E) |
| Payer l'abonnement | T1 | Réglages › Abonnement | `billing.*` | `company-billing-pay`, `billing-persona-matrix` | Stripe sandbox réel (E) |
| Cloisonnement | tous | — | `CompanyScope` | `security-cross-tenant`, `two-company-isolation` | toute nouvelle route (F) |
