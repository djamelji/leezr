<?php

namespace App\Modules\Workforce\Employees;

use App\Core\Modules\Capabilities;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleManifest;

class WorkforceModule implements ModuleDefinition
{
    public static function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            key: 'workforce',
            domain: 'hr', // R2.4 — functional domain (catalogue facets, presentation only)
            name: 'Workforce',
            description: 'Employee management, contracts, compensation, and time tracking',
            surface: 'hr',
            sortOrder: 200,
            capabilities: new Capabilities(
                navItems: [
                    // ADR-947 : no own personal entry any more — « Mon activité » is the « Aujourd'hui » / « Mes absences »
                    // sections of « Mon espace » (Core), shown there by the `employment` capability. The old address redirects.
                    // PRODUCT-UX-3 (P3-B) : l'accueil RH « À traiter » est consolidé dans l'accueil
                    // Company unique (/dashboard, section fixe en tête). Plus d'entrée de nav propre ;
                    // la route company-workforce redirige vers /dashboard (deep-link compat).
                    // E2 (ADR-690) : espace « Ressources humaines » (group workforce), gating fin par activité.
                    // ADR-754 (P2) — l'entrée « Employés » est remplacée par l'entrée unique
                    // « Collaborateurs » (Core, MembersModule). La route employés reste résolvable
                    // (deep-link / fiche RH détaillée), mais n'a plus d'entrée de nav dédiée.
                    // E2 / ADR-729 (M6.A) : « Temps & présences » = pointage/réel (cockpit, pointages, feuilles),
                    // DISTINCT du planning prévisionnel désormais porté par l'entrée « Planning » dédiée.
                    // N'apparaît que si l'utilisateur peut LIRE le pointage (timesheet_view) → pas de menu mort
                    // (time_manage/*_approve seuls ne donnent pas la lecture ; l'index route exige timesheet_view).
                    // ADR-767 : l'entrée unique « Collaborateurs » (Core) est une entrée de STRUCTURE, donc
                    // masquée aux rôles non administratifs. Depuis ADR-754 (retrait de « Employés », surface
                    // `hr`), un manager/RH NON administratif détenant `workforce.view` n'avait plus AUCUNE
                    // entrée vers ses collaborateurs. On restitue cet accès pour ces seuls profils
                    // (`operationalOnly` → jamais en double de l'entrée Core côté management) ; le
                    // périmètre de données reste décidé par WorkforceAccess (soi + rapports, ou RH).
                    ['key' => 'workforce-people', 'title' => 'Collaborators', 'to' => ['name' => 'company-people'], 'icon' => 'tabler-users', 'permission' => 'workforce.view', 'surface' => 'hr', 'operationalOnly' => true, 'group' => 'team', 'sort' => 10],
                    // ADR-818 — « Embauches » : dossiers d'embauche (sur place ou à distance), progression, finalisation.
                    ['key' => 'workforce-hiring', 'title' => 'Hiring', 'to' => ['name' => 'company-workforce-hiring'], 'icon' => 'tabler-user-check', 'permission' => 'workforce.manage', 'surface' => 'hr', 'group' => 'team', 'sort' => 15],
                    // ADR-822 — registre des contrats (lecture ; actions sur la fiche collaborateur).
                    // ADR-874 — the live operational day. ADR-914 A : it leaves « Équipe » and opens the Planning group as
                    // « Aujourd'hui » : slots, absences, presence and replacements are handled in one place (B1 makes it a view).
                    ['key' => 'workforce-cockpit', 'title' => 'Today', 'to' => ['name' => 'company-workforce-cockpit'], 'icon' => 'tabler-layout-dashboard', 'permission' => 'workforce.view', 'surface' => 'hr', 'group' => 'time', 'sort' => 1],
                    // ADR-914 A (DP-1, DP-10 = b) — « À décider » is no longer a menu entry nor a badge : decisions are taken from
                    // the Home widget, which links to the detailed list (company-workforce-requests, route and guard unchanged).
                    // ADR-873 — communication & reporting RH. ADR-914 A (FA-06) : opened by its own rights (announcements or the
                    // company-wide view), never by the general consultation right alone.
                    ['key' => 'workforce-communications', 'title' => 'Announcements', 'to' => ['name' => 'company-workforce-communications'], 'icon' => 'tabler-speakerphone', 'permission' => 'workforce.view',
                        'anyPermission' => ['workforce.announcements_manage', 'workforce.view_all'], 'surface' => 'hr', 'group' => 'team', 'sort' => 15],
                    // ADR-914 A (FA-06) — the contract register needs the contract right.
                    ['key' => 'workforce-contracts', 'title' => 'Employment contracts', 'to' => ['name' => 'company-workforce-contracts'], 'icon' => 'tabler-file-text', 'permission' => 'workforce.contracts', 'allPermissions' => ['workforce.view'], 'surface' => 'hr', 'group' => 'team', 'sort' => 16],
                    ['key' => 'workforce-time', 'title' => 'Time Tracking', 'to' => ['name' => 'company-workforce-time'], 'icon' => 'tabler-clock', 'permission' => 'workforce.timesheet_view', 'surface' => 'hr', 'group' => 'time', 'sort' => 20],
                    ['key' => 'workforce-organization', 'title' => 'Organization', 'to' => ['name' => 'company-workforce-organization-tab', 'params' => ['tab' => 'departments']], 'icon' => 'tabler-hierarchy-2', 'permission' => \App\Modules\Workforce\Settings\WorkforceSettingsAccess::BASE, 'anyPermission' => \App\Modules\Workforce\Settings\WorkforceSettingsAccess::CONFIGURE, 'surface' => 'hr', 'group' => 'settings', 'sort' => 20, 'settings' => ['section' => 'organization', 'level' => 'essential']], // ADR-914 A (DP-4)
                    // ADR-639 (W-B) : « Paramètres RH » (hub agrégateur) remplace l'ancien lien « Configuration »
                    // dans la navigation ; la route configuration reste valide (redirige vers le hub — deep-links).
                    // ADR-792 (L2) : informations & documents demandés par poste — mode parallèle.
                    ['key' => 'workforce-requirements', 'title' => 'Requested information & documents', 'to' => ['name' => 'company-workforce-requirements'], 'icon' => 'tabler-checklist', 'anyPermission' => ['settings.manage', 'documents.configure'], 'surface' => 'structure', 'group' => 'settings', 'sort' => 25, 'settings' => ['section' => 'documents', 'level' => 'essential']], // ADR-948 : « Dossiers & documents » section of Réglages
                    ['key' => 'workforce-settings', 'title' => 'HR Settings', 'to' => ['name' => 'company-workforce-settings-tab', 'params' => ['tab' => 'general']], 'icon' => 'tabler-adjustments-cog', 'permission' => \App\Modules\Workforce\Settings\WorkforceSettingsAccess::BASE, 'anyPermission' => \App\Modules\Workforce\Settings\WorkforceSettingsAccess::CONFIGURE, 'surface' => 'structure', 'group' => 'settings', 'sort' => 30, 'settings' => ['section' => 'organization', 'level' => 'regular']], // ADR-914 A (DP-4)
                ],
                routeNames: [],
                globalSearchSources: [\App\Modules\Workforce\Search\JobRolesGlobalSearchSource::class, \App\Modules\Workforce\Search\ContractsGlobalSearchSource::class], // ADR-935
                searchEntries: [ // ADR-935 — reachable screens outside the menu, same guards as their page (definePage)
                    ['key' => 'search-workforce-requests', 'kind' => 'page', 'title' => 'Requests', 'to' => ['name' => 'company-workforce-requests'], 'icon' => 'tabler-inbox', 'anyPermission' => ['workforce.leave_approve', 'workforce.timesheet_approve', 'workforce.timesheet_approve_team', 'workforce.time_manage', 'workforce.expenses_approve', 'workforce.planning_publish', 'workforce.planning_publish_team', 'workforce.contracts', 'documents.manage', 'roles.manage', 'workforce.leave_manage', 'workforce.manage', 'workforce.payroll_validate'], 'group' => 'decide'],
                    ['key' => 'search-workforce-onboarding', 'kind' => 'page', 'title' => 'HR assistant', 'to' => ['name' => 'company-workforce-onboarding'], 'icon' => 'tabler-wand', 'permission' => 'workforce.manage', 'surface' => 'structure', 'group' => 'settings'],
                    ['key' => 'search-hire', 'kind' => 'action', 'title' => 'Hire', 'to' => ['name' => 'company-workforce-hiring', 'query' => ['new' => '1']], 'icon' => 'tabler-user-plus', 'permission' => 'workforce.manage', 'group' => 'team'],
                ],
                priorityProviders: [\App\Modules\Workforce\Home\WorkforceHomePriorities::class], // ADR-776
                decisionProviders: [\App\Modules\Workforce\Requests\WorkforceDecisions::class, \App\Modules\Workforce\Conventions\ConventionChangeDecisions::class], // ADR-912 (U1), ADR-916
                actions: [ // ADR-775 — même intention « Ajouter une personne » pour qui gère les fiches sans inviter
                    ['key' => 'team.add-employee', 'space' => 'team', 'icon' => 'tabler-user-plus', 'to' => ['name' => 'company-people', 'query' => ['action' => 'create']], 'permission' => 'workforce.manage', 'excludePermission' => 'members.invite', 'home' => true, 'primary' => true, 'sort' => 10],
                ],
                middlewareKey: 'workforce',
            ),
            permissions: [
                ['key' => 'workforce.view', 'label' => 'View Employees', 'hint' => 'View employee list and basic details.'],
                ['key' => 'workforce.manage', 'label' => 'Manage Employees', 'hint' => 'Create, edit, and manage employees.'],
                // W-G2 (ADR-642) — capacités distinctes import/export (data egress & création en masse).
                ['key' => 'workforce.export', 'label' => 'Export Employees', 'hint' => 'Export the employee list (within your visibility, no sensitive data).'],
                ['key' => 'workforce.import', 'label' => 'Import Employees', 'is_admin' => true, 'hint' => 'Bulk-import new employees from a CSV file.'],
                ['key' => 'workforce.contracts', 'label' => 'Manage Contracts', 'is_admin' => true, 'hint' => 'Create and manage employment contracts.'],
                ['key' => 'workforce.compensation_read', 'label' => 'View Compensation', 'is_admin' => true, 'hint' => 'View salary and compensation details.'],
                ['key' => 'workforce.compensation_manage', 'label' => 'Manage Compensation', 'is_admin' => true, 'hint' => 'Modify salary and compensation plans.'],
                ['key' => 'workforce.sensitive_read', 'label' => 'View Sensitive Data', 'is_admin' => true, 'hint' => 'Access SSN, IBAN, and other sensitive fields.'],
                // ADR-817 (D4) — CONSULTER tous les dossiers de la Company sans pouvoir les modifier (la modification
                // reste `workforce.manage`, bornée au périmètre). Jamais ajoutée implicitement à un rôle existant.
                ['key' => 'workforce.view_all', 'label' => 'View All Employee Files', 'is_admin' => true, 'hint' => 'Read every employee file of the company (no modification).'],
                ['key' => 'workforce.time_manage', 'label' => 'Manage Time Entries', 'hint' => 'Correct and manage time tracking entries.'],
                ['key' => 'workforce.time_approve', 'label' => 'Lock Timesheets for Payroll', 'is_admin' => true, 'hint' => 'Validate and approve employee timesheets.'],
                ['key' => 'workforce.admin', 'inert' => true /* ADR-807 : guards nothing (ADR-800/806) — kept, see ADR-807 §2 */, 'label' => 'Workforce Administration', 'is_admin' => true, 'hint' => 'Full workforce administration access.'],
                ['key' => 'workforce.timesheet_view', 'label' => 'View Timesheets', 'hint' => 'View own timesheets.'],
                ['key' => 'workforce.timesheet_submit', 'label' => 'Submit Timesheets', 'hint' => 'Submit timesheets for approval.'],
                ['key' => 'workforce.timesheet_approve', 'label' => 'Approve Timesheets (Company)', 'is_admin' => true, 'hint' => 'Approve or reject any employee\'s submitted timesheets (company-wide).'],
                // B3-checkpoint (ADR-699) — approbation limitée au PÉRIMÈTRE MANAGÉRIAL (rapports directs),
                // à attribuer explicitement (hors bundles par défaut). Jamais d'auto-approbation par cette seule clé.
                // C3.1 (ADR-907) — qualify the missing time of the people in one's TIME perimeter (never one's own) ; given
                // explicitly (never through `time_manage`), so a validator can settle what blocks his validation.
                ['key' => 'workforce.presence_qualify', 'label' => 'Qualify missing time (own perimeter)', 'hint' => 'Qualify late arrivals, early departures and absences of people in your time perimeter (never your own).'],
                ['key' => 'workforce.timesheet_approve_team', 'label' => 'Approve Timesheets (Team)', 'hint' => 'Approve or reject timesheets of your direct reports only (not your own).'],
                // ADR-870 — coordinates of clock-time positions (never in a default bundle: assigned explicitly ; every read logged).
                // ADR-873 — expense approval and internal announcements
                ['key' => 'workforce.expenses_approve', 'label' => 'Approve expense reports', 'hint' => 'Approve or reject expense reports of employees in one\'s perimeter (never one\'s own).'],
                ['key' => 'workforce.announcements_manage', 'label' => 'Publish announcements', 'hint' => 'Publish internal announcements and follow technical read acknowledgements.'],
                ['key' => 'workforce.time_geo_view', 'label' => 'View clock-time positions', 'hint' => 'See the coordinates captured at clock time (others only see the zone verdict). Each consultation is logged.'],
            ],
            bundles: [
                [
                    'key' => 'workforce.expenses_management',
                    'label' => 'Expense reports (approval)',
                    'hint' => 'Approve or reject expense reports.',
                    'permissions' => ['workforce.expenses_approve'],
                ],
                [
                    'key' => 'workforce.announcements',
                    'label' => 'Internal announcements',
                    'hint' => 'Publish announcements and follow read acknowledgements.',
                    'permissions' => ['workforce.announcements_manage'],
                ],
                // ADR-870 — clock-time coordinates: a bundle of its own, never part of a default profile (assigned explicitly).
                [
                    'key' => 'workforce.time_positions',
                    'label' => 'Clock-time positions',
                    'hint' => 'See the coordinates captured at clock time (every consultation is logged).',
                    'permissions' => ['workforce.time_geo_view'],
                ],
                // E2.1 (ADR-691) — profils de référence cohérents : toute capacité de gestion est
                // empaquetée avec la capacité de LECTURE correspondante (manage ⇒ view au niveau du
                // bundle). La nav/les guards restent gardés sur la lecture ; les endpoints restent
                // stricts (pas d'élargissement implicite des droits).
                [
                    'key' => 'workforce.team',
                    'label' => 'Team Management',
                    'hint' => 'View and manage employees, correct and view time entries.',
                    // + timesheet_view / planning_view : un chef d'équipe VOIT les pointages et le planning.
                    'permissions' => ['workforce.view', 'workforce.manage', 'workforce.time_manage', 'workforce.timesheet_view', 'workforce.planning_view', 'workforce.export'],
                ],
                [
                    'key' => 'workforce.hr_management',
                    'label' => 'HR Management',
                    'hint' => 'Full HR access: employees, contracts, compensation, sensitive data.',
                    // + workforce.view : une RH doit voir la liste des collaborateurs, l'organisation et les
                    // paramètres ; + timesheet_view/planning_view pour la visibilité temps/planning.
                    'permissions' => ['workforce.view', 'workforce.contracts', 'workforce.compensation_read', 'workforce.compensation_manage', 'workforce.sensitive_read', 'workforce.admin', 'workforce.import', 'workforce.export', 'workforce.timesheet_view', 'workforce.planning_view'],
                    'is_admin' => true,
                    'sensitive' => true, // ADR-803 : rémunération et données sensibles — présenté à part
                ],
                [
                    // ADR-817 (D4) — consultation seule de tous les dossiers (moindre privilège). Nouveau groupe, à
                    // attribuer explicitement : aucun groupe ni rôle existant n'est modifié (pas d'élargissement implicite).
                    'key' => 'workforce.hr_consultation',
                    'label' => 'Employee Files (read-only)',
                    'hint' => 'Read every employee file of the company, without modifying it.',
                    'permissions' => ['workforce.view', 'workforce.view_all'],
                    'is_admin' => true,
                ],
                [
                    'key' => 'workforce.manager',
                    'label' => 'Team Manager (planning & approvals)',
                    'hint' => 'Direct reports only: build & publish planning, qualify missing time, decide absences and approve timesheets — no compensation, never for oneself.',
                    // Manager opérationnel : équipe + planning + validations congés/feuilles. SANS rémunération,
                    // SANS contrats, SANS paie. VOIT Collaborateurs, Temps, Congés, Organisation.
                    // ADR-910 R2 (GA-05) — a TEAM manager acts on his direct reports only : team variants, no « see all »
                    // (granting this group to a role adds these ; roles already configured are never changed)
                    'permissions' => ['workforce.view', 'workforce.timesheet_view', 'workforce.timesheet_approve_team', 'workforce.planning_view', 'workforce.planning_manage', 'workforce.planning_publish_team', 'workforce.leave_request', 'workforce.leave_approve', 'workforce.presence_qualify'],
                    'is_admin' => true,
                ],
                [
                    'key' => 'workforce.operations',
                    'label' => 'Operations Supervisor',
                    'hint' => 'Manage time clocking and planning day-to-day — no contracts, no payroll.',
                    // Responsable d'exploitation : gestion pointages + planning. VOIT Collaborateurs, Temps, Organisation.
                    'permissions' => ['workforce.view', 'workforce.timesheet_view', 'workforce.time_manage', 'workforce.timesheet_approve', 'workforce.planning_view', 'workforce.planning_manage', 'workforce.planning_publish'],
                    'is_admin' => true,
                ],
                [
                    'key' => 'workforce.time_validation',
                    'label' => 'Time Validation',
                    'hint' => 'View, manage and approve time entries and timesheets.',
                    // + timesheet_view : valider/gérer implique de VOIR les pointages.
                    'permissions' => ['workforce.timesheet_view', 'workforce.time_manage', 'workforce.time_approve'],
                    'is_admin' => true,
                ],
                [
                    'key' => 'workforce.timesheet_employee',
                    'label' => 'Timesheet (Employee)',
                    'hint' => 'View and submit own timesheets.',
                    'scope' => 'own', // ADR-803 : ses propres données
                    'permissions' => ['workforce.timesheet_view', 'workforce.timesheet_submit'],
                ],
                [
                    'key' => 'workforce.timesheet_management',
                    'label' => 'Timesheet Management',
                    'hint' => 'Approve and manage timesheets.',
                    'permissions' => ['workforce.timesheet_view', 'workforce.timesheet_submit', 'workforce.timesheet_approve', 'workforce.time_approve'],
                ],
                // B3-checkpoint (ADR-699) — profil « validateur d'équipe » : valide les feuilles de ses
                // RAPPORTS DIRECTS seulement (pas Company). Bundle DÉDIÉ (ne modifie aucun bundle existant).
                [
                    'key' => 'workforce.timesheet_team_approver',
                    'label' => 'Timesheet Team Approver',
                    'scope' => 'team', // ADR-803 : ses rapports directs seulement
                    'hint' => 'Approve/reject timesheets of direct reports only (team perimeter).',
                    'permissions' => ['workforce.timesheet_view', 'workforce.timesheet_approve_team'],
                ],
                // C3.1 — dedicated profile (modifies no existing bundle) : qualify the missing time of one's perimeter
                [
                    'key' => 'workforce.presence_qualifier',
                    'label' => 'Missing time qualifier',
                    'hint' => 'Qualify late arrivals, early departures and absences of people in your time perimeter.',
                    'permissions' => ['workforce.timesheet_view', 'workforce.presence_qualify'],
                ],
            ],
            scope: 'company',
            type: 'addon',
            commercialStatus: 'available', // COM-FIX-01 (CF2) — qualifié à la vente : déclaration explicite (défaut = non vendable)
            // ADR-794 (L4) — contributions PROPOSÉES (jamais imposées) : définitions canoniques existantes.
            // ADR-803 — module pilote de la configuration guidée (Accès → Temps de travail → Confirmation).
            setup: [
                'steps' => ['access', 'working_time'],
                'readiness' => \App\Modules\Workforce\Settings\WorkforceSetupReadiness::class,
                'first_use' => \App\Modules\Workforce\Employees\Setup\FirstPersonFirstUse::class, // ADR-962.7
            ],
            contributions: [
                'version' => 1,
                'fields' => [['ref' => 'hire_date'], ['ref' => 'contract_type'], ['ref' => 'iban']],
                'documents' => [['ref' => 'id_card'], ['ref' => 'rib']],
                'requirements' => [
                    ['target' => 'field:hire_date', 'level' => 'default', 'stage' => 'hire',
                        'reason' => ['fr' => "Sert au suivi de l'ancienneté, des congés et des échéances de contrat.", 'en' => 'Used for seniority, leave and contract milestones.']],
                    ['target' => 'field:contract_type', 'level' => 'default', 'stage' => 'hire',
                        'reason' => ['fr' => 'Détermine les règles applicables au collaborateur (durée, période d’essai).', 'en' => 'Determines the rules that apply to the employee (term, probation).']],
                    ['target' => 'document:id_card', 'level' => 'configurable_required', 'stage' => 'hire',
                        'reason' => ['fr' => "Vérification de l'identité lors de l'embauche.", 'en' => 'Identity check at hiring.']],
                    ['target' => 'field:iban', 'level' => 'recommended', 'stage' => 'onboarding',
                        'reason' => ['fr' => 'Permet le remboursement des frais.', 'en' => 'Allows expense reimbursements.']],
                ],
            ],
            dataExtract: [\App\Modules\Workforce\Employees\Extract\WorkforceExtract::class], // P1a — Data Extract Engine
        );
    }
}
