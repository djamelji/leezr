<?php

namespace App\Modules\Workforce\Employees\Http;

use App\Http\Controllers\Controller;
use App\Core\Workforce\ConventionCollective;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Modules\Workforce\Security\WorkforceAccess;
use App\Modules\Workforce\UseCases\ActivateContractUseCase;
use App\Modules\Workforce\UseCases\CreateContractUseCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContractController extends Controller
{
    /** ADR-822 — company-wide contract register (read only, employee perimeter of the reader). */
    public function register(Request $request): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');
        $visible = WorkforceAccess::hasViewAll($request, 'employee') ? null : WorkforceAccess::visibleEmployeeIds($request, 'employee');
        $filters = $request->only(['status', 'contract_type', 'search']) + ['ending_soon' => $request->boolean('ending_soon'), 'amendments' => $request->boolean('amendments')];
        $page = \App\Modules\Workforce\ReadModels\ContractRegisterReadModel::list($companyId, $visible, $filters, (int) $request->query('per_page', 20));

        return response()->json(['data' => $page->items(), 'total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'counts' => \App\Modules\Workforce\ReadModels\ContractRegisterReadModel::counts($companyId, $visible),
            'attention' => \App\Modules\Workforce\ReadModels\ContractRegisterReadModel::attention($companyId, $visible)]);
    }

    public function index(Request $request, int $employeeId): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');
        $employee = Employee::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($employeeId);

        // ADR-634 : la compensation n'est exposée que sous workforce.compensation_read.
        $with = ['conventionCollective:id,idcc,short_name'];
        if (WorkforceAccess::canReadCompensation($request)) {
            $with[] = 'compensationPlans';
        }

        $contracts = EmploymentContract::withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->where('company_id', $companyId)
            ->with($with)
            ->orderByDesc('start_date')
            ->get();

        return response()->json($contracts);
    }

    public function store(Request $request, int $employeeId): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');
        $employee = Employee::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($employeeId);

        $validated = $request->validate([
            'contract_type' => 'required|in:cdi,cdd,stage,alternance,freelance',
            'work_model_key' => 'required|in:horaire,forfait_jours,forfait_heures',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after:start_date',
            'probation_end_date' => 'nullable|date|after:start_date',
            'weekly_hours' => 'nullable|numeric|min:0|max:99',
            'base_salary_cents' => 'nullable|integer|min:0',
            'currency' => 'nullable|string|size:3',
            'pay_frequency' => 'nullable|in:monthly,biweekly,weekly',
            'overtime_rate_bps' => 'nullable|integer|min:1|max:10000', // ADR-924 : an explicit contractual rate, or nothing
            'part_time_derogation' => 'nullable|string|max:500', // ADR-928 : written reason of a part time below the minimum
            'cdd_reason' => 'nullable|string|max:300', // ADR-934 : the legal reason of a fixed-term contract (asked before the document is final)
            'convention_collective_id' => 'nullable|integer|exists:convention_collectives,id',
            'compensation_type' => 'nullable|in:monthly,hourly,daily,piece,mixed',
            'hourly_rate_cents' => 'nullable|integer|min:0',
            'daily_rate_cents' => 'nullable|integer|min:0',
            // C2 (ADR-907)
            'time_basis' => 'nullable|in:full_time,part_time',
            'forfait_days' => 'nullable|integer|min:1|max:366',
            'forfait_reference_start' => ['nullable', 'regex:/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/'], // Lot 4 — contractual reference period
            'forfait_hours_volume' => 'nullable|numeric|min:0.5|max:3000', 'forfait_hours_period' => 'nullable|in:week,month,year',
            'professional_category' => 'nullable|string|max:64',
            'classification_coefficient' => 'nullable|string|max:32',
            'classification' => 'nullable|string|max:120',
            'establishment_id' => 'nullable|integer',
            // C2.1 — a convention on the contract is an EXCEPTION to the company's / establishment's : its reason is required
            'convention_exception_reason' => 'nullable|required_with:convention_collective_id|string|min:5|max:500',
            'category_ref_id' => 'nullable|integer',
        ]);

        // ADR-767 : fixer une rémunération exige `workforce.compensation_manage` (créer un contrat
        // — `workforce.contracts` — ne donne pas le droit de décider du salaire).
        $setsCompensation = isset($validated['base_salary_cents']) || isset($validated['hourly_rate_cents']) || isset($validated['daily_rate_cents']) || in_array($validated['compensation_type'] ?? null, ['piece', 'mixed'], true);
        abort_if($setsCompensation && ! WorkforceAccess::canManageCompensation($request), 403, 'Not authorized to set compensation.');

        // ADR-768 : une règle métier refusée (chevauchement de contrats) est une erreur 422 lisible,
        // pas une 500. Seule la DomainException du use case est traduite — rien d'autre n'est masqué.
        try {
            $contract = app(CreateContractUseCase::class)->execute(
                employee: $employee,
                contractType: $validated['contract_type'],
                workModelKey: $validated['work_model_key'],
                startDate: $validated['start_date'],
                // C2.1 : a days package has no weekly duration (was forced to 35) ; an hourly contract keeps the legacy 35 when absent
                weeklyHours: $validated['work_model_key'] === 'forfait_jours' ? null : (float) ($validated['weekly_hours'] ?? 35.00),
                endDate: $validated['end_date'] ?? null,
                probationEndDate: $validated['probation_end_date'] ?? null,
                baseSalaryCents: $validated['base_salary_cents'] ?? null,
                currency: $validated['currency'] ?? null, // CU : the Market's currency
                payFrequency: $validated['pay_frequency'] ?? 'monthly',
                overtimeRateBps: isset($validated['overtime_rate_bps']) ? (int) $validated['overtime_rate_bps'] : null,
                conventionCollectiveId: isset($validated['convention_collective_id'])
                    ? (int) $validated['convention_collective_id']
                    : null,
                compensationType: $validated['compensation_type'] ?? 'monthly',
                hourlyRateCents: isset($validated['hourly_rate_cents']) ? (int) $validated['hourly_rate_cents'] : null,
                dailyRateCents: isset($validated['daily_rate_cents']) ? (int) $validated['daily_rate_cents'] : null,
                terms: array_intersect_key($validated, array_flip(['time_basis', 'forfait_days', 'forfait_reference_start', 'forfait_hours_volume', 'forfait_hours_period', 'professional_category', 'classification_coefficient', 'classification', 'establishment_id', 'category_ref_id', 'convention_exception_reason', 'part_time_derogation', 'cdd_reason'])),
            );
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['start_date' => [$e->getMessage()]]], 422);
        }

        // ADR-634/767 : la compensation n'est renvoyée que sous workforce.compensation_read.
        $contract->load(WorkforceAccess::canReadCompensation($request)
            ? ['conventionCollective:id,idcc,short_name', 'compensationPlans']
            : ['conventionCollective:id,idcc,short_name']);

        return response()->json($contract, 201);
    }

    public function activate(Request $request, int $employeeId, int $contractId): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');
        Employee::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($employeeId);

        $contract = EmploymentContract::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->findOrFail($contractId);

        try {
            $contract = app(ActivateContractUseCase::class)->execute($contract, $request->user());
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($contract);
    }

    /** ADR-773 — abandon d'un contrat en BROUILLON (jamais entré en vigueur). Motif obligatoire, audité. */
    public function cancel(Request $request, int $employeeId, int $contractId): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');
        $contract = EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $employeeId)->findOrFail($contractId);
        $data = $request->validate(['reason' => 'required|string|max:500']);

        return response()->json(app(\App\Modules\Workforce\UseCases\CancelDraftContractUseCase::class)->execute($contract, $request->user(), $data['reason']));
    }

    public function conventions(Request $request): JsonResponse
    {
        // ADR-938 : the trade's proposals for the company (+ its confirmed one) — never the generic list of the market
        $company = $request->attributes->get('company');
        $ids = collect(app(\App\Modules\Workforce\Conventions\ConventionDiscovery::class)->forCompany($company)['candidates'])->pluck('id')
            ->merge(array_filter([$company->convention_confirmed_at ? $company->default_convention_collective_id : null]))->all();
        $conventions = ConventionCollective::query()->whereIn('id', $ids)
            ->orderBy('short_name')
            ->get(['id', 'idcc', 'short_name', 'full_name']);

        return response()->json($conventions);
    }
}
