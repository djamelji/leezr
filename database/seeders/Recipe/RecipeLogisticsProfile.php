<?php

namespace Database\Seeders\Recipe;

use App\Core\Documents\DocumentTemplate;
use App\Core\Fields\FieldActivation;
use App\Core\Fields\FieldDefinition;
use App\Core\Models\Company;
use App\Core\Workforce\Employee;
use App\Core\Workforce\JobRole;
use App\Core\Workforce\PayrollRun;
use App\Core\Workforce\TimesheetPeriod;
use App\Modules\Workforce\Contract\Services\ContractTemplateService;
use App\Modules\Workforce\UseCases\ComputePayrollUseCase;
use App\Modules\Workforce\UseCases\CreateDocumentTemplateUseCase;
use App\Modules\Workforce\UseCases\CreatePayrollRunUseCase;
use App\Modules\Workforce\UseCases\GenerateTimesheetUseCase;

/**
 * R0 — the reference profiles of the demo company « Leezr Logistics » (DevSeeder, slug leezr-logistics) :
 *   manager@ (team manager, administrative, no HR record), rh-nopay@ (HR without pay), salarie@ (employee : a current
 *   CDI started 2026-01-01 but RECORDED on the recipe day — rights to take over, no accrual), mf2-sanscontrat@ (no
 *   contract), mf2-partiel@ (part-time 24 h recorded before its start), mf2-manager@ (an employee who manages the two
 *   others) ; an employer field (vehicle_type) mandatory and left empty for the MF-2 people ; a job role ; one computed
 *   pay run and one draft timesheet ; the company document templates the editor and generation journeys open.
 * Modules stay as DevSeeder enabled them (workforce_signature included) : company-module-toggle resets the contract
 * add-on itself (e2e:reset-module-addon) and reaches « available » with it.
 */
class RecipeLogisticsProfile extends RecipeProfile
{
    public const JOB_ROLE = 'Préparateur de commandes (recette)';

    public const PAY_RUN = ['2026-12-01', '2026-12-31'];

    public const TIMESHEET = ['2027-01-11', '2027-01-17'];

    protected function seed(): void
    {
        $company = Company::where('slug', 'leezr-logistics')->firstOrFail();
        $owner = $company->memberships()->where('role', 'owner')->firstOrFail()->user;

        // ── access profiles ──
        $manager = $this->companyRole($company, 'recette-manager', 'Manager equipe', true, [
            'workforce.leave_approve', 'workforce.leave_request', 'workforce.leave_view_all', 'workforce.planning_manage', 'workforce.planning_publish',
            'workforce.planning_view', 'workforce.timesheet_approve', 'workforce.timesheet_view', 'workforce.view',
        ]);
        $hr = $this->companyRole($company, 'recette-rh-nopay', 'RH (sans paie)', true, [
            'workforce_documents.generate', 'workforce_documents.manage_templates', 'workforce_documents.sign', 'workforce_documents.view',
            'workforce.admin', 'workforce.compensation_manage', 'workforce.compensation_read', 'workforce.contracts', 'workforce.export', 'workforce.import',
            'workforce.leave_approve', 'workforce.leave_manage', 'workforce.leave_request', 'workforce.leave_view_all', 'workforce.planning_view',
            'workforce.sensitive_read', 'workforce.timesheet_view', 'workforce.view',
        ]);
        $employeeRole = $this->companyRole($company, 'recette-salarie', 'Salarie', false, [
            'workforce.leave_request', 'workforce.timesheet_submit', 'workforce.timesheet_view',
        ]);

        $this->member($company, $this->user('manager@leezr.test', 'Marc', 'Manager'), $manager);
        $this->member($company, $this->user('rh-nopay@leezr.test', 'Rita', 'Humaines'), $hr);

        // ── MF-2 people ──
        $salarieUser = $this->user('salarie@leezr.test', 'Sal', 'Arie');
        $none = $this->user('mf2-sanscontrat@leezr.test', 'Nina', 'MF2');
        $part = $this->user('mf2-partiel@leezr.test', 'Paul', 'MF2');
        $lead = $this->user('mf2-manager@leezr.test', 'Mona', 'MF2');
        foreach ([$salarieUser, $none, $part, $lead] as $u) {
            $this->member($company, $u, $employeeRole);
        }

        $salarie = $this->employee($company, $salarieUser, '2026-01-01');
        $this->activeContract($salarie, 'cdi', 35, '2026-01-01'); // recorded now (the recipe day) : after its start
        $leadEmployee = $this->employee($company, $lead, '2026-06-01');
        $this->activeContract($leadEmployee, 'cdi', 35, '2026-06-01', '2026-05-20 09:00:00');
        $this->employee($company, $none, '2026-06-01', $leadEmployee->id);
        $partEmployee = $this->employee($company, $part, '2026-06-01', $leadEmployee->id);
        $this->activeContract($partEmployee, 'cdi', 24, '2026-06-01', '2026-05-20 09:00:00');

        // ── an employer field required by the company, empty for the MF-2 people (J-02) ──
        $vehicle = FieldDefinition::whereNull('company_id')->where('code', 'vehicle_type')->where('scope', FieldDefinition::SCOPE_COMPANY_USER)->firstOrFail();
        FieldActivation::updateOrCreate(['company_id' => $company->id, 'field_definition_id' => $vehicle->id], ['enabled' => true, 'required_override' => true]);

        // ── a job role of the company ──
        JobRole::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id, 'title' => self::JOB_ROLE], ['source' => 'company']);

        // ── pay and time : one computed pay run, one draft timesheet (the payroll and time use cases) ──
        $run = PayrollRun::withoutGlobalScopes()->where('company_id', $company->id)
            ->where('idempotency_key', "payroll:{$company->id}:".self::PAY_RUN[0].':'.self::PAY_RUN[1])->first()
            ?? app(CreatePayrollRunUseCase::class)->execute($company->id, self::PAY_RUN[0], self::PAY_RUN[1], $owner->id);
        if ($run->status === PayrollRun::STATUS_DRAFT) {
            app(ComputePayrollUseCase::class)->execute($run, $owner->id);
        }
        $bob = Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('email', 'bob@leezr.test')->firstOrFail();
        if (! TimesheetPeriod::withoutGlobalScopes()->where('employee_id', $bob->id)->whereDate('period_start', self::TIMESHEET[0])->exists()) {
            app(GenerateTimesheetUseCase::class)->execute($company->id, $bob->id, self::TIMESHEET[0], self::TIMESHEET[1]);
        }

        $this->templates($company, $owner->id);
    }

    /**
     * company_cdi_default : the company's default CDI, v1 published + v2 DRAFT (the editor journey writes in it) ;
     * recipe_cdi_published : a copy of Platform's common CDI, published (read-only, changed through a new version) ;
     * recipe_attestation_travail : an active employee template « Attestation de travail » (document generation).
     * Built with the contract template service ; only the copy's code and name are set, the service keeping the
     * Platform code by design.
     */
    private function templates(Company $company, int $actor): void
    {
        $common = DocumentTemplate::whereNull('company_id')->where('code', 'contract_cdi_fr_demo')->where('subject_type', ContractTemplateService::SUBJECT)
            ->orderByDesc('version')->firstOrFail();
        $own = fn (string $code) => DocumentTemplate::withoutGlobalScopes()->where('company_id', $company->id)->where('code', $code);

        if (! $own('company_cdi_default')->exists()) {
            $v1 = ContractTemplateService::duplicateFromPlatform($company, $common->id, $actor);
            $v1->update(['code' => 'company_cdi_default', 'name' => 'Mon CDI (défaut)', 'version' => 1]);
            ContractTemplateService::publish($company, $v1->id, $actor);
            ContractTemplateService::setDefault($company, $v1->id, $actor);
            ContractTemplateService::createVersion($company, $v1->id, $actor); // v2, draft
        }

        if (! $own('recipe_cdi_published')->exists()) {
            $copy = ContractTemplateService::duplicateFromPlatform($company, $common->id, $actor);
            $copy->update(['code' => 'recipe_cdi_published', 'name' => 'CDI publié (recette)', 'version' => 1]);
            ContractTemplateService::publish($company, $copy->id, $actor);
        }

        if (! $own('recipe_attestation_travail')->exists()) {
            app(CreateDocumentTemplateUseCase::class)->execute(
                companyId: $company->id, code: 'recipe_attestation_travail', name: 'Attestation de travail', subjectType: 'employee',
                bodyHtml: '<h1>Attestation de travail</h1><p>Nous attestons que {{ employee.full_name }} est employé(e) par {{ company.name }}.</p>',
                variablesSchema: [
                    ['key' => 'employee.full_name', 'label' => 'Nom complet du salarié', 'type' => 'string'],
                    ['key' => 'company.name', 'label' => "Nom de l'entreprise", 'type' => 'string'],
                ],
                actorId: $actor,
            );
        }
    }
}
