<?php

namespace App\Modules\Workforce\Employees\Http;

use App\Core\Workforce\LeaveType;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\ReadModels\LeaveTypeReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveTypeController extends Controller
{
    private const TYPE_RULES = [
        'code' => 'required|string|max:20',
        'name' => 'required|string|max:100',
        'description' => 'nullable|string|max:500',
        'accrual_mode' => 'required|string|in:monthly,annual,none,custom',
        'annual_entitlement_hundredths' => 'nullable|integer|min:0',
        'max_balance_hundredths' => 'nullable|integer|min:0',
        'carry_over_hundredths' => 'nullable|integer|min:0',
        'carry_over_deadline_month' => 'nullable|integer|min:1|max:12',
        'requires_approval' => 'nullable|boolean',
        'is_paid' => 'nullable|boolean',
        'sort_order' => 'nullable|integer',
        // Finalisation 2 (ADR-908) — the Company's policy of the type
        'category' => 'nullable|in:paid_leave,sickness,work_accident,commute_accident,authorized,personal,unauthorized,medical_appointment,family_event,training,other',
        'durations' => 'nullable|array', 'durations.*' => 'in:full,partial,multi',
        'counting_unit' => 'nullable|in:minutes,hours,days,half_days',
        'justification_policy' => 'nullable|in:required,optional,none',
        'justification_delay_hours' => 'nullable|integer|min:1|max:2160',
        'min_notice_days' => 'nullable|integer|min:0|max:365', // ADR-962.68 : notice to file a request (a Company preference)
        'extendable' => 'nullable|boolean',
        'declarable_by' => 'nullable|array', 'declarable_by.*' => 'in:employee,manager,hr',
        'validated_by' => 'nullable|array', 'validated_by.*' => 'in:manager,hr',
        'payroll_effect' => 'nullable|in:paid,unpaid,variable',
        'template_key' => 'nullable|string|max:40',
    ];

    /** the policy fields a Company may set even on a Market (system) type : never its code nor its accrual */
    private const POLICY_FIELDS = ['category', 'durations', 'counting_unit', 'justification_policy', 'justification_delay_hours', 'min_notice_days', 'extendable', 'declarable_by', 'validated_by', 'payroll_effect', 'description', 'sort_order'];

    public function index(Request $request): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');

        $types = $request->boolean('all') ? LeaveTypeReadModel::allForCompany($companyId) : LeaveTypeReadModel::forCompany($companyId);
        if (\App\Core\System\SchemaGate::ready('absences')) { // ADR-910 R3 (GA-10) — the policy state of each type, with its proposal
            $types->each(fn ($t) => $t->setAttribute('policy_review', \App\Modules\Workforce\Absences\AbsencePolicyReview::state(\App\Core\Workforce\LeaveType::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $t->id)->first())));
        }

        return response()->json($types);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');
        $validated = $this->policyOnly($request->validate(self::TYPE_RULES));
        $this->assertFloor($companyId, $validated);

        $type = LeaveType::create(array_merge($validated, [
            'company_id' => $companyId,
            'is_system' => false,
            'enabled' => true,
        ]));

        return response()->json($type->fresh(), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $type = LeaveType::withoutCompanyScope()
            ->where('company_id', $request->attributes->get('company_id'))
            ->findOrFail($id);

        $rules = collect(self::TYPE_RULES)
            ->map(fn ($rule) => is_string($rule) ? str_replace('required|', 'nullable|', $rule) : $rule)
            ->merge(['enabled' => 'nullable|boolean'])
            ->toArray();
        $data = $this->policyOnly($request->validate($rules));
        if ($type->is_system) { // Finalisation 2 : a Market type keeps its code / accrual ; its POLICY is the Company's
            $identity = array_diff_key($data, array_flip(array_merge(self::POLICY_FIELDS, ['enabled'])));
            foreach ($identity as $k => $v) { // the same value resent by the form is fine ; a CHANGE is refused, never ignored silently
                if ($v !== null && (string) $v !== (string) ($k === 'annual_entitlement_days' ? $type->annual_entitlement_hundredths / 100 : $type->getAttribute($k))) {
                    return response()->json(['message' => 'Cannot update a system leave type (only its policy).', 'errors' => [$k => [__('absences.system_identity')]]], 422);
                }
            }
            $data = array_intersect_key($data, array_flip(array_merge(self::POLICY_FIELDS, ['enabled'])));
        }
        $this->assertFloor((int) $type->company_id, $data + ['category' => $type->category]);
        $type->update($data);
        if (\App\Core\System\SchemaGate::ready('absences') && array_intersect_key($data, array_flip(['category', 'justification_policy'])) !== []) {
            // ADR-959.7 — the month the right applies from (the Company's statement), never after the confirmation month
            $from = $request->validate(['acquisition_from' => ['nullable', 'date_format:Y-m', 'before_or_equal:'.now()->format('Y-m'), 'after_or_equal:'.now()->subMonths(23)->format('Y-m')]])['acquisition_from'] ?? null;
            $opened = ($type->metadata['acquisition']['status'] ?? null) === 'to_configure';
            \App\Modules\Workforce\Absences\AbsencePolicyReview::confirm($type, (int) $request->user()->id, $from); // ADR-910 R3 (GA-10) : a decision, traced
            if ($opened) {
                app(\App\Modules\Workforce\UseCases\AccrueLeaveUseCase::class)->catchUpType($type->fresh());
            }
        }

        return response()->json($type->fresh());
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $type = LeaveType::withoutCompanyScope()
            ->where('company_id', $request->attributes->get('company_id'))
            ->findOrFail($id);

        if ($type->is_system) {
            return response()->json(['message' => 'Cannot delete a system leave type.'], 422);
        }
        if ($type->leaveRequests()->exists()) {
            if (\App\Core\System\SchemaGate::ready('absences')) { // Finalisation 2 : a used type is ARCHIVED, its history kept
                $type->update(['archived_at' => now(), 'enabled' => false]);

                return response()->json(['message' => 'Leave type archived.', 'archived' => true]);
            }

            return response()->json(['message' => 'Cannot delete a leave type with existing requests.'], 422);
        }

        $type->delete();

        return response()->json(['message' => 'Leave type deleted.']);
    }

    /** Finalisation 2 — archive / restore (a used type is never deleted) and the suggested templates (names, no legal value) */
    public function archive(Request $request, int $id): JsonResponse
    {
        $type = LeaveType::withoutCompanyScope()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
        $archive = $request->boolean('archived', true);
        $type->update(['archived_at' => $archive ? now() : null, 'enabled' => ! $archive]);

        return response()->json($type->fresh());
    }

    public function templates(Request $request): JsonResponse
    {
        $cid = (int) $request->attributes->get('company_id');
        $existing = LeaveType::withoutCompanyScope()->where('company_id', $cid)->pluck('category')->filter()->all();

        return response()->json(['templates' => array_values(array_map(fn ($k) => ['key' => $k, 'name' => __('absences.categories.'.$k), 'exists' => in_array($k, $existing, true)],
            \App\Modules\Workforce\Absences\AbsenceFileService::CATEGORIES))]);
    }

    private function policyOnly(array $d): array
    {
        // an empty optional amount (e.g. no annual entitlement for a type « without accrual ») is never written as NULL
        // into a NOT NULL column (it was a 500) : the column default applies
        foreach (['annual_entitlement_hundredths', 'carry_over_hundredths', 'sort_order'] as $k) {
            if (array_key_exists($k, $d) && $d[$k] === null) {
                unset($d[$k]);
            }
        }
        if (! \App\Core\System\SchemaGate::ready('absences')) {
            return array_diff_key($d, array_flip(['category', 'durations', 'counting_unit', 'justification_policy', 'justification_delay_hours', 'extendable', 'declarable_by', 'validated_by', 'payroll_effect', 'template_key']));
        }

        return $d;
    }

    /** a Market floor for the category is never weakened by the Company (document policy, delay) */
    private function assertFloor(int $companyId, array $d): void
    {
        if (empty($d['category']) || ! \App\Core\System\SchemaGate::ready('absences')) {
            return;
        }
        $company = \App\Core\Models\Company::withoutGlobalScopes()->where('id', $companyId)->first();
        $r = \App\Modules\Workforce\Counting\CountingRules::read($company, null, now()->toDateString(), 'absence_category_floor');
        $floor = $r['usable'] ? ($r['value'][$d['category']]['justification'] ?? null) : null;
        $p = \App\Modules\Workforce\Absences\AbsenceFileService::POLICIES;
        if ($floor && array_key_exists('justification_policy', $d) && ($p[$d['justification_policy'] ?? 'none'] ?? 0) < ($p[$floor] ?? 0)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['justification_policy' => __('absences.below_floor', ['floor' => $floor])]);
        }
    }
}
