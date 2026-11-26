# A — Cartographie fonctionnelle (statut réel, 2026-11-26)

Sources :
- code (`resources/js/pages`, `routes/company.php`, `php artisan route:list`, `schedule:list`) ;
- crawl des menus réels de 16 personas sur le clone ;
- scénarios B.

**Volume** : 401 routes API concernent Workforce (sur 1 138) ; 29 pages Company Workforce, plus la fiche Personnes, plus 6 pages Platform.

**Statut réel** :
- **Opérationnel** : le parcours complet a fonctionné en recette d'audit.
- **Partiel** : il fonctionne, mais avec une anomalie majeure du registre C.
- **Développé, non opérationnel** : le code existe, mais une condition d'exploitation manque.
- **Bloqué (décision)** : l'arrêt est volontaire et documenté.

## 1. Company

| Domaine | Pages (menu) | API principales | Permissions clés | Statut réel | Anomalies |
|---|---|---|---|---|---|
| Personnes & fiche | `/company/people`, `/company/people/employee-{id}/{onglet}` | `employees/*`, `functions`, `time-policies` | `workforce.view`, `manage`, `view_all`, `contracts` | **Opérationnel** en lecture ; création, avenants et fin non rejoués (⏸) | GA-19, GA-26 |
| Statut salarié / indépendant | fiche › Temps & absences › « Statut, rémunération et prestations » | `employees/{id}/acts…` | `compensation_manage` | **Partiel** | GA-19 |
| Fonctions complémentaires | fiche › Informations & emploi | `employees/{id}/functions` | `manage` | **Opérationnel** (fonction échue refusée au planning) | — |
| Mode de suivi | fiche › Temps & absences ; Réglages › pointage | `time-policies`, `me/time-policy` | `time_manage` | **Opérationnel** : mode, origine et historique lisibles | — |
| Planning | `/company/workforce/planning` (semaine, jour, postes, mois) | `planning/shifts*`, `publish`, `availability`, `coverage` | `planning_manage`, `planning_publish` | **Partiel** : créer et publier fonctionnent | GA-05, GA-08, GA-15 |
| Conformité du planning | barre et aperçu de publication | `shifts/publish/preview` | — | FR : **bloqué (décision)**, non opposable tant que les règles restent « à revoir » ; à la création, le repos quotidien et les 10 h sont contrôlés | GA-15 |
| Présence / détection | Cockpit, Temps › Aujourd'hui / Présences, Demandes | `planning/presence-incidents*`, `presence-detection/health` | `presence_qualify`, `time_manage`, `timesheet_approve_team` | **Développé, non opérationnel** sur leezr.test (planificateur inactif, signalé à l'écran) ; **opérationnel** avec la commande isolée | GA-20 |
| Journée canonique | panneau « Journée » (planning, temps) | `employees/{id}/workday*` | selon l'action | **Partiel** | GA-07 |
| Absences : déclaration | Absences › Demandes › « Déclarer une absence » ; fiche | `employees/{id}/workday/absence` | `leave_approve` | **Opérationnel** (totale, partielle, plusieurs jours) | GA-07, GA-27, GA-31 |
| Absences : types | Absences › « Types de congés » | `leaves/types*` | `leave_manage` | **Partiel** : création conforme | GA-10, GA-24, GA-34 |
| Justificatifs | dossier d'absence, uniquement via la Journée ou « Mes absences » | `absences/{id}/*` | salarié / `leave_manage` / `leave_approve` | **Développé, non opérationnel** : sans antivirus (leezr.test), sans notifications, sans file RH | GA-06, GA-09, GA-11, GA-12 |
| Arrêt de travail / AT-MP | section du dossier (catégories maladie, AT, trajet) | `absences/{id}/stoppage` | `leave_manage` | **Partiel** : délais « non déterminables » (Market non validé) ; absent des types existants | GA-10 |
| Congés (demandes, soldes, calendrier) | Absences › Demandes / Calendrier / Soldes ; « Mon activité » › Demander un congé | `leaves*`, `me/leaves*`, `deduction-preview` | `leave_request`, `leave_approve`, `leave_view_all` | **Partiel** | GA-16, GA-17 |
| Clôture des congés (C5) | Absences › Soldes › aperçu | `leaves/closing-preview` | `leave_manage` | **Bloqué (décision)** : aperçu hypothétique conforme | — |
| Acquisition (C5) | — (commande planifiée `leave:accrue`) | — | — | **Opérationnel** si le planificateur tourne ; garde de période absente | GA-18 |
| Feuilles de temps | Temps › Feuilles de temps ; détail `/time/{id}` | `timesheets*` | `time_manage` (générer), `timesheet_approve` (approuver), **`time_approve`** (verrouiller) | **Partiel** | GA-03, GA-14, GA-22 |
| Déclaration d'heures / journées | « Mon activité » › Déclarer ma semaine / Confirmer ma journée | `me/day-declarations*` | `timesheet_submit` | **Opérationnel** en lecture ; envoi non rejoué | — |
| Pré-paie (C6) | Préparation de la paie › Périodes / Régularisations / DSN ; détail d'une période | `payroll/*` | `payroll_prepare`, `payroll_validate`, `payroll_export` | **Partiel**, dangereux en l'état | GA-01, GA-02, GA-04 |
| Décompte C4 | détail d'une période › « Décompte du temps » | `counting/*` | — | **Bloqué (décision)** : moteur historique actif ; nouveau moteur sur règles validées seulement (0 en FR) | GA-04 |
| Prestations à l'acte | fiche › Prestations ; « Mon activité » | `acts/*` | `compensation_manage` | non rejoué (⏸) | — |
| DSN | Paie › Déclarations (DSN) | `dsn/*` | `payroll_export` | **Non opérationnel** (aucune déclaration, mapping non configuré) | — |
| Demandes & validations | `/company/workforce/requests` | agrégateur | selon le domaine | **Opérationnel** ; ne contient ni les justificatifs ni les incidents pour un manager sans droit de qualification | GA-09 |
| Communication & reporting | `/company/workforce/communications` | `announcements`, `reporting` | `announcements_manage`, « voir tout » | **Partiel** | GA-32 |

## 2. Employee (libre-service)

| Écran | Contenu observé | Statut |
|---|---|---|
| Mon activité, salarié déclaratif (mobile, clair et sombre) | journée, déclaration de semaine, Mes absences, demande de congé, incidents | **Opérationnel** ; aucun débordement horizontal ; 7 champs sans libellé (GA-30) |
| Mon activité, forfait jours (mobile) | « Confirmer ma journée », compteur sans solde (honnête) | **Opérationnel** |
| Mon activité, indépendant | pointage, congés, période de paie | **Incohérent** (GA-19) |
| Mon activité, multi-fonctions | « À régulariser » (retard, départ) avec « Justifier » | **Opérationnel**, mais absent du menu (GA-21) |
| Mon espace (documents, bulletins, signatures) | 4 onglets | **Opérationnel** (lecture) |

## 3. Platform

| Page | Persona | Statut |
|---|---|---|
| Markets › FR › Règles | `gov-mgr`, super-admin | 37 règles « à revoir », 0 validée, aucun relecteur juridique désigné |
| Markets › GB › Règles | idem | « essentiel incomplet (5) », Workforce non activable (honnête) |
| Modules › Planning / Congés & Absences | idem | lecture ; manifeste en anglais |
| Référentiels Workforce | idem | lecture seule ; convention Métallurgie non appliquée |
| Catalogue › Métiers (JobDomains) | idem | Logistique, Restauration et Coiffure présents (créés par un administrateur sur le clone) |

## 4. Matrice de droits observée (société 1 ; reflète leezr)

| Rôle | Périmètre réel Absences | Feuilles | Planning | Qualifier la présence | Verrouiller la paie |
|---|---|---|---|---|---|
| Propriétaire | société | société | société | oui | oui (contournement propriétaire) |
| RH (sans paie) | société | lecture | lecture | non | non |
| Manager equipe | **société** (GA-05) | **société** | **société** | **non** (GA-20) | non |
| Responsable exploitation | — | société | société | oui (`time_manage`) | non |
| Gestionnaire paie | — | — | — | — | **non** : 0 rôle a `time_approve` (GA-22) |
| Salarié | soi | soi | soi | — | — |
