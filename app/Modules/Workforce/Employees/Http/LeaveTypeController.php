<?php

namespace App\Modules\Workforce\Employees\Http;

use App\Modules\Workforce\Absences\AbsencePolicyReview;

use App\Core\Workforce\LeaveType;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\ReadModels\LeaveTypeReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveTypeController extends Controller
{
    private const TYPE_RULES = [
        'code' => 'required|string|max:50', // ADR-962.69 (C4) : as the column and the convention codes (conv_*)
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
        // ADR-962.69 (C4) : the category list lives once, in AbsenceCategory (ADR-962.70) (see typeRules())
        'durations' => 'nullable|array', 'durations.*' => 'in:full,partial,multi',
        'counting_unit' => 'nullable|in:minutes,hours,days,half_days',
        'justification_policy' => 'nullable|in:required,optional,none',
        'justification_delay_hours' => 'nullable|integer|min:1|max:2160',
        'min_notice_days' => 'nullable|integer|min:0|max:365', // ADR-962.68 : notice to file a request (a Company preference)
        'extendable' => 'nullable|boolean',
        'declarable_by' => 'nullable|array', 'declarable_by.*' => 'in:employee,manager,hr',
        'validated_by' => 'nullable|array', 'validated_by.*' => 'in:manager,hr',
        'payroll_effect' => 'nullable|in:paid,unpaid,variable',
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
        $validated = $this->policyOnly($request->validate(self::typeRules()));
        $this->assertFloor($companyId, $validated);

        $type = LeaveType::create(array_merge($validated, [
            'company_id' => $companyId,
            'is_system' => false,
            'enabled' => true,
            'metadata' => ['origin' => 'company'], // ADR-962.70 : the exact origin
        ]));
        // ADR-962.69 (C3) — an administrator who creates a type WITH its category and its document rule decides its policy :
        // the save is the confirmation (audited) ; without them the type stays to confirm
        if (\App\Core\System\SchemaGate::ready('absences') && ! empty($validated['category']) && ! empty($validated['justification_policy'])) {
            \App\Modules\Workforce\Absences\AbsencePolicyReview::confirm($type, (int) $request->user()->id);
        }

        return response()->json($type->fresh(), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $type = LeaveType::withoutCompanyScope()
            ->where('company_id', $request->attributes->get('company_id'))
            ->findOrFail($id);

        $rules = collect(self::typeRules())
            ->map(fn ($rule) => is_string($rule) ? str_replace('required|', 'nullable|', $rule) : $rule)
            ->merge(['enabled' => 'nullable|boolean'])
            ->toArray();
        $data = $this->policyOnly($request->validate($rules));
        // M-D.1 — an agreement / company-policy type (RTT…) : its annual entitlement IS the Company's decision (its agreement),
        // never a figure Leezr proposes ; a statutory type keeps the law's (or the Market rule's)
        $companyEntitlement = AbsencePolicyReview::entitlementIsCompanys($type);
        $allowed = array_merge(self::POLICY_FIELDS, ['enabled'], $companyEntitlement ? ['annual_entitlement_hundredths'] : []);
        if ($type->is_system) { // Finalisation 2 : a Market type keeps its code / accrual ; its POLICY is the Company's
            $identity = array_diff_key($data, array_flip($allowed));
            foreach ($identity as $k => $v) { // the same value resent by the form is fine ; a CHANGE is refused, never ignored silently
                if ($v !== null && (string) $v !== (string) ($k === 'annual_entitlement_days' ? $type->annual_entitlement_hundredths / 100 : $type->getAttribute($k))) {
                    return response()->json(['message' => 'Cannot update a system leave type (only its policy).', 'errors' => [$k => [__('absences.system_identity')]]], 422);
                }
            }
            $data = array_intersect_key($data, array_flip($allowed));
        }
        // M-D.1 — opening the acquisition of such a type requires the Company's figure (0 is a decision : nothing acquired)
        $opening = $companyEntitlement && ($type->metadata['acquisition']['status'] ?? null) === 'to_configure'
            && array_intersect_key($data, array_flip(['category', 'justification_policy'])) !== [];
        if ($opening && ! array_key_exists('annual_entitlement_hundredths', $data)) {
            return response()->json(['message' => __('absences.entitlement_required'), 'errors' => ['annual_entitlement_hundredths' => [__('absences.entitlement_required')]]], 422);
        }
        $entitlementBefore = (int) $type->annual_entitlement_hundredths;
        $this->assertFloor((int) $type->company_id, $data + ['category' => $type->category]);
        $policyBefore = $type->only(array_diff(self::POLICY_FIELDS, ['description', 'sort_order']));
        $wasConfirmed = ($type->metadata['policy']['status'] ?? null) === 'confirmed';
        $type->update($data);
        // ADR-962.69 (C3) — the policy is (re)confirmed by a decision on it : a type not yet confirmed saved with its policy
        // (the drawer requires category + document rule), or a CHANGE of a policy value ; a rename / reorder confirms nothing
        $policyChanged = $type->fresh()->only(array_keys($policyBefore)) != $policyBefore;
        if (\App\Core\System\SchemaGate::ready('absences') && array_intersect_key($data, array_flip(['category', 'justification_policy'])) !== [] && (! $wasConfirmed || $policyChanged)) {
            // ADR-959.7 — the month the right applies from (the Company's statement), never after the confirmation month
            $from = $request->validate(['acquisition_from' => ['nullable', 'date_format:Y-m', 'before_or_equal:'.now()->format('Y-m'), 'after_or_equal:'.now()->subMonths(23)->format('Y-m')]])['acquisition_from'] ?? null;
            $opened = ($type->metadata['acquisition']['status'] ?? null) === 'to_configure';
            \App\Modules\Workforce\Absences\AbsencePolicyReview::confirm($type, (int) $request->user()->id, $from); // ADR-910 R3 (GA-10) : a decision, traced
            if ($companyEntitlement && array_key_exists('annual_entitlement_hundredths', $data)) {
                AbsencePolicyReview::recordEntitlement($type->fresh(), (int) $request->user()->id, $entitlementBefore);
            }
            if ($opened) {
                app(\App\Modules\Workforce\UseCases\AccrueLeaveUseCase::class)->catchUpType($type->fresh());
            }
        } elseif ($companyEntitlement && array_key_exists('annual_entitlement_hundredths', $data)
            && ((int) $data['annual_entitlement_hundredths'] !== $entitlementBefore || ($type->metadata['acquisition']['entitlement'] ?? null) === null)) {
            // the figure changed (a new agreement) or is now stated : future months only, never a rewrite of the ledger
            AbsencePolicyReview::recordEntitlement($type->fresh(), (int) $request->user()->id, $entitlementBefore);
        }

        // M-D.2 — the end of the period of an agreement type : an explicit statement (a cap, 0 included), never inferred
        if ($request->has('period_end')) {
            $pe = $request->validate(['period_end' => 'array', 'period_end.carry_over_hundredths' => 'required|integer|min:0|max:36600',
                'period_end.carry_over_deadline_month' => 'nullable|integer|min:1|max:12'])['period_end'];
            abort_unless($companyEntitlement, 422, __('absences.period_end_not_company'));
            AbsencePolicyReview::recordPeriodEnd($type->fresh(), (int) $request->user()->id, (int) $pe['carry_over_hundredths'], $pe['carry_over_deadline_month'] ?? null);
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

    /** ADR-962.69 (C4) — the validation rules, the category list taken from its single source */
    private static function typeRules(): array
    {
        return self::TYPE_RULES + ['category' => ['nullable', \Illuminate\Validation\Rule::in(\App\Modules\Workforce\Absences\AbsenceCategory::values())]];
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
            return array_diff_key($d, array_flip(['category', 'durations', 'counting_unit', 'justification_policy', 'justification_delay_hours', 'extendable', 'declarable_by', 'validated_by', 'payroll_effect', 'min_notice_days']));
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
