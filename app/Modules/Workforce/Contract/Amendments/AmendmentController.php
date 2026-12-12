<?php

namespace App\Modules\Workforce\Contract\Amendments;

use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\EmploymentContractAmendment as Amendment;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * ADR-867 — contract amendments of one employee + the contractual situation at a date.
 * Reads: workforce.view (+ employee scope). Writes: workforce.contracts ; compensation changes additionally need
 * workforce.compensation_manage and are only shown with workforce.compensation_read (ADR-634/767).
 */
class AmendmentController extends Controller
{
    public function __construct(private readonly AmendmentService $service) {}

    public function index(Request $request, int $employeeId): JsonResponse
    {
        $employee = $this->employee($request, $employeeId);
        $date = $request->query('date', now()->toDateString());
        $situation = ContractSituation::at($employee, $date);
        $amendments = Amendment::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->orderByDesc('effective_date')->orderByDesc('id')->get();

        return response()->json([
            'date' => $date,
            'situation' => $situation ? $this->presentSituation($request, $situation) : null,
            'amendments' => $amendments->map(fn ($a) => $this->present($request, $a))->values(),
        ]);
    }

    public function store(Request $request, int $employeeId, int $contractId): JsonResponse
    {
        $employee = $this->employee($request, $employeeId);
        $contract = EmploymentContract::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)->findOrFail($contractId);
        $data = $request->validate([
            'type' => 'required|string|in:'.implode(',', Amendment::TYPES),
            'effective_date' => 'required|date',
            'changes' => 'required|array|min:1',
            'reason' => 'nullable|string|max:500',
            'regularisation' => 'boolean',
        ]);
        $this->guardCompensation($request, array_keys($data['changes']));
        abort_if(($data['regularisation'] ?? false) && ! WorkforceAccess::canManageCompensation($request) && ! $request->user()->hasCompanyPermission($request->attributes->get('company'), 'workforce.manage'), 403);

        return $this->run(fn () => $this->service->create($contract, $data['type'], $data['effective_date'], $data['changes'], $request->user(), $data['reason'] ?? null, (bool) ($data['regularisation'] ?? false)), $request, 201);
    }

    public function submit(Request $request, int $employeeId, int $amendmentId): JsonResponse
    {
        $a = $this->amendment($request, $employeeId, $amendmentId);
        $data = $request->validate(['expected_version' => 'required|integer', 'signature_request_id' => 'nullable|integer']);

        return $this->run(fn () => $this->service->submitForSignature($a, (int) $data['expected_version'], $request->user(), $data['signature_request_id'] ?? null), $request);
    }

    public function sign(Request $request, int $employeeId, int $amendmentId): JsonResponse
    {
        $a = $this->amendment($request, $employeeId, $amendmentId);
        // the document recorded as signed is one generated FOR this amendment, in this company — never an arbitrary id
        $data = $request->validate(['expected_version' => 'required|integer', 'document_id' => ['nullable', 'integer',
            \Illuminate\Validation\Rule::exists('generated_documents', 'id')->where('company_id', $a->company_id)->where('subject_type', 'contract_amendment')->where('subject_id', $a->id)]]);

        return $this->run(fn () => $this->service->recordSignature($a, (int) $data['expected_version'], $request->user(), $data['document_id'] ?? null), $request);
    }

    public function cancel(Request $request, int $employeeId, int $amendmentId): JsonResponse
    {
        $a = $this->amendment($request, $employeeId, $amendmentId);
        $data = $request->validate(['expected_version' => 'required|integer', 'reason' => 'required|string|min:3|max:500']);

        return $this->run(fn () => $this->service->cancel($a, (int) $data['expected_version'], $request->user(), $data['reason']), $request);
    }

    /** ADR-885 — generate the amendment document (existing generation engine, default amendment template). */
    public function document(Request $request, int $employeeId, int $amendmentId): JsonResponse
    {
        $a = $this->amendment($request, $employeeId, $amendmentId);
        $data = $request->validate(['expected_version' => 'required|integer', 'template_code' => 'nullable|string|max:100']);
        if ($refusal = \App\Company\Fields\ReadModels\CompanyLegalIdentity::contractRefusal((int) $a->company_id)) {
            return response()->json($refusal, 422);
        }
        $code = $data['template_code'] ?? \App\Core\Documents\DocumentTemplate::query()->whereNull('company_id')->where('subject_type', 'contract_amendment')->where('is_active', true)->orderBy('id')->value('code');
        if (! $code) {
            return response()->json(['message' => __('amendments.no_template'), 'errors' => ['template_code' => [__('amendments.no_template')]]], 422);
        }

        return $this->run(fn () => $this->service->generateDocument($a, (int) $data['expected_version'], $request->user(), $code), $request);
    }

    /** ADR-885 — send the amendment document for electronic signature (existing signature module). */
    public function requestSignature(Request $request, int $employeeId, int $amendmentId): JsonResponse
    {
        $a = $this->amendment($request, $employeeId, $amendmentId);
        $data = $request->validate(['expected_version' => 'required|integer']);

        return $this->run(fn () => $this->service->requestElectronicSignature($a, (int) $data['expected_version'], $request->user()), $request);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function run(callable $op, Request $request, int $status = 200): JsonResponse
    {
        try {
            return response()->json(['amendment' => $this->present($request, $op())], $status);
        } catch (StaleAmendmentException $e) {
            return response()->json(['message' => $e->getMessage(), 'conflict' => true, 'current' => $this->present($request, $e->current->fresh() ?? $e->current)], 409);
        } catch (AmendmentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => [$e->field => [$e->getMessage()]]], 422);
        } catch (\DomainException $e) { // ADR-885 — generation / signature engines refuse with a domain message
            return response()->json(['message' => $e->getMessage(), 'errors' => ['amendment' => [$e->getMessage()]]], 422);
        }
    }

    private function employee(Request $request, int $employeeId): Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($employeeId);
    }

    private function amendment(Request $request, int $employeeId, int $amendmentId): Amendment
    {
        $employee = $this->employee($request, $employeeId);
        $a = Amendment::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)->findOrFail($amendmentId);
        $this->guardCompensation($request, $a->changedFields());

        return $a;
    }

    private function guardCompensation(Request $request, array $fields): void
    {
        abort_if(array_intersect($fields, Amendment::COMPENSATION_FIELDS) !== [] && ! WorkforceAccess::canManageCompensation($request), 403, 'Not authorized to change compensation.');
    }

    private function present(Request $request, Amendment $a): array
    {
        $canComp = WorkforceAccess::canReadCompensation($request);

        return [
            'id' => $a->id, 'contract_id' => $a->contract_id, 'type' => $a->type, 'status' => $a->status,
            'effective_date' => $a->effective_date?->toDateString(), 'reason' => $a->reason, 'version' => $a->lock_version,
            'signature_mode' => $a->signature_mode, 'signature_request_id' => $a->signature_request_id, 'document_id' => $a->document_id,
            'signed_at' => $a->signed_at?->toIso8601String(), 'applied_at' => $a->applied_at?->toIso8601String(),
            'cancelled_at' => $a->cancelled_at?->toIso8601String(), 'cancel_reason' => $a->cancel_reason,
            'created_at' => $a->created_at?->toIso8601String(),
            // ADR-894 — the REAL state of the electronic signature (who signed, who is still expected) : roles only
            'signature' => $a->signature_request_id ? (function () use ($a) {
                $req = \App\Modules\Workforce\Signature\Models\SignatureRequest::withoutGlobalScopes()->with('signers')
                    ->where('company_id', $a->company_id)->where('id', $a->signature_request_id)->first();

                return $req ? ['status' => $req->status, 'signers' => $req->signers->sortBy('order')->map(fn ($x) => ['role' => $x->role, 'status' => $x->status])->values()] : null;
            })() : null,
            'changes' => collect($a->changes ?? [])->map(fn ($c) => in_array($c['field'], Amendment::COMPENSATION_FIELDS, true) && ! $canComp
                ? ['field' => $c['field'], 'before' => null, 'after' => null, 'masked' => true] : $c)->values(),
        ];
    }

    private function presentSituation(Request $request, array $s): array
    {
        $values = $s['values'];
        if (! WorkforceAccess::canReadCompensation($request)) {
            foreach (Amendment::COMPENSATION_FIELDS as $f) {
                $values[$f] = null;
            }
        }

        return ['contract_id' => $s['contract']->id, 'contract_status' => $s['contract']->status, 'values' => $values, 'origins' => $s['origins'], 'amendments' => $s['amendments']];
    }
}
