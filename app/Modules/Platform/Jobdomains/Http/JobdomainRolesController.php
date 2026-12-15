<?php

namespace App\Modules\Platform\Jobdomains\Http;

use App\Core\Jobdomains\Jobdomain;
use App\Core\Jobdomains\JobdomainRole;
use App\Modules\Platform\Jobdomains\JobdomainRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/** MF-5 — « Rôles du métier » of a trade : one list, one sheet per role (read : trade read right ; write : trade write right). */
class JobdomainRolesController extends Controller
{
    public function __construct(private readonly JobdomainRoles $roles) {}

    public function index(int $id): JsonResponse
    {
        return response()->json($this->roles->list(Jobdomain::findOrFail($id)));
    }

    /** the contract templates of the trade and the common ones, with the roles they serve and the other trades using them */
    public function library(int $id): JsonResponse
    {
        return response()->json(['templates' => $this->roles->templates(Jobdomain::findOrFail($id))]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'key' => ['nullable', 'string', 'max:56', 'regex:/^[a-z0-9_]+$/'],
            'kind' => ['required', Rule::in(JobdomainRole::KINDS)],
            'access_role_key' => ['nullable', 'string', 'max:64'],
        ]);

        return response()->json($this->roles->create(Jobdomain::findOrFail($id), $data, $request->user()?->id), 201);
    }

    public function update(Request $request, int $id, int $roleId): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $data = $request->validate([
            'kind' => ['sometimes', Rule::in(JobdomainRole::KINDS)],
            'access_role_key' => ['sometimes', 'nullable', 'string', 'max:64'],
            'confirm_access' => ['sometimes', 'boolean'],
            'function_key' => ['sometimes', 'nullable', 'string', 'max:64'],
            'write_function' => ['sometimes', 'boolean'],
            'label' => ['sometimes', 'string', 'max:120'],
        ]);
        $role = JobdomainRole::where('jobdomain_id', $jd->id)->findOrFail($roleId);

        return response()->json($this->roles->update($jd, $role, $data, $request->user()?->id));
    }

    public function destroy(Request $request, int $id, int $roleId): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);

        return response()->json($this->roles->remove($jd, JobdomainRole::where('jobdomain_id', $jd->id)->findOrFail($roleId), $request->user()?->id));
    }

    /** associates (or detaches) an existing contract template with a professional role — no copy */
    public function contract(Request $request, int $id, int $roleId): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $data = $request->validate(['template_id' => ['required', 'integer'], 'detach' => ['sometimes', 'boolean']]);
        $role = JobdomainRole::where('jobdomain_id', $jd->id)->findOrFail($roleId);

        return response()->json($this->roles->attach($jd, $role, (int) $data['template_id'], $request->user()?->id, (bool) ($data['detach'] ?? false)));
    }

    /** MF-5 — duplicate a template to adapt it for this role (the copy replaces the source for the role). */
    public function duplicateContract(Request $request, int $id, int $roleId): JsonResponse
    {
        $jd = Jobdomain::findOrFail($id);
        $data = $request->validate(['template_id' => ['required', 'integer']]);
        $role = JobdomainRole::where('jobdomain_id', $jd->id)->findOrFail($roleId);

        return response()->json($this->roles->duplicateFor($jd, $role, (int) $data['template_id'], $request->user()?->id), 201);
    }
}
