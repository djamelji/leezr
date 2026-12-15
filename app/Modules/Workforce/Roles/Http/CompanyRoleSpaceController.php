<?php

namespace App\Modules\Workforce\Roles\Http;

use App\Http\Controllers\Controller;
use App\Modules\Workforce\Contract\JobContractChoice;
use App\Modules\Workforce\Roles\CompanyRoleSpace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** MF-5 — the company's ONE « Rôles » space : list, role sheets, main access of a job, separating a shared access. */
class CompanyRoleSpaceController extends Controller
{
    public function __construct(private CompanyRoleSpace $space) {}

    public function index(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');

        return response()->json($this->space->list($company, $request->user()->hasCompanyPermission($company, 'roles.view')));
    }

    public function job(Request $request, int $id): JsonResponse
    {
        return response()->json($this->space->jobSheet($request->attributes->get('company'), $id));
    }

    public function access(Request $request, int $id): JsonResponse
    {
        return response()->json($this->space->accessSheet($request->attributes->get('company'), $id));
    }

    public function link(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['company_role_id' => ['required', 'integer']]);

        return response()->json($this->space->link($request->attributes->get('company'), $id, (int) $data['company_role_id'], $request->user()));
    }

    /** MF-5 — the contract templates the company may choose for a job role, and the choice */
    public function contractOptions(Request $request): JsonResponse
    {
        return response()->json(['templates' => JobContractChoice::options($request->attributes->get('company'))]);
    }

    public function chooseContract(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $data = $request->validate(['code' => ['nullable', 'string', 'max:120']]);
        JobContractChoice::choose($company, $id, $data['code'] ?? null, (int) $request->user()->id);

        return response()->json($this->space->jobSheet($company, $id));
    }

    public function separate(Request $request, int $id): JsonResponse
    {
        return response()->json($this->space->separate($request->attributes->get('company'), $id, $request->user()));
    }
}
