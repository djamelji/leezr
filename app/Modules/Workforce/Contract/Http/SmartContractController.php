<?php

namespace App\Modules\Workforce\Contract\Http;

use App\Core\Models\Company;
use App\Modules\Workforce\Contract\Services\ContractPreviewService;
use App\Modules\Workforce\Contract\SmartContract;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-934 — the smart contract of the employee's job function : the template proposed, the contract types the company
 * may choose (and why a type is not available), what is missing before the document is final, and a preview of the
 * document as it would be composed for a chosen type (preview only : the stored contract is never changed).
 */
class SmartContractController
{
    public function show(Request $request): JsonResponse
    {
        $d = $request->validate(['employee_id' => 'required|integer', 'contract_type' => 'nullable|in:cdi,cdd,stage,alternance,interim']);
        [$company, $contract] = $this->subject($request, (int) $d['employee_id']);

        return response()->json(SmartContract::forContract($company, $contract, $d['contract_type'] ?? null));
    }

    /** ADR-934.1 — the smart contract of a job function, before any contract (hiring assistant) */
    public function options(Request $request): JsonResponse
    {
        $d = $request->validate(['job_role_id' => 'required|integer']);
        $companyId = (int) $request->attributes->get('company_id');
        $role = \App\Core\Workforce\JobRole::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail((int) $d['job_role_id']);

        return response()->json(SmartContract::forFunction(Company::findOrFail($companyId), $role));
    }

    public function preview(Request $request): JsonResponse
    {
        $d = $request->validate(['employee_id' => 'required|integer', 'contract_type' => 'required|in:cdi,cdd,stage,alternance']);
        [$company, $contract] = $this->subject($request, (int) $d['employee_id']);
        $smart = SmartContract::forContract($company, $contract, $d['contract_type']);
        abort_unless($smart['template'] !== null, 422, __('No contract template for this job function.'));
        $template = ContractPreviewService::template($company->id, (int) $smart['template']['id']);
        $variables = ContractPreviewService::variables($request, (clone $contract)->forceFill(['contract_type' => $d['contract_type']]), $company);

        return response()->json(['preview' => true, 'smart' => $smart,
            'html' => ContractPreviewService::render(($template->header_html ?? '').$template->body_html.($template->footer_html ?? ''), $variables)]);
    }

    private function subject(Request $request, int $employeeId): array
    {
        abort_unless(WorkforceAccess::canViewEmployeeData($request, $employeeId, 'employee'), 403);
        $companyId = (int) $request->attributes->get('company_id');
        $resolved = ContractPreviewService::resolveContractSubject($companyId, $employeeId);
        abort_if($resolved['error'] !== null, 422, (string) $resolved['error']);

        return [Company::findOrFail($companyId), $resolved['contract']];
    }
}
