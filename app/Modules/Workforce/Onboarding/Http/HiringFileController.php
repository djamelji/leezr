<?php

namespace App\Modules\Workforce\Onboarding\Http;

use App\Modules\Workforce\Onboarding\Dpae\DpaeFormality;
use App\Modules\Workforce\Onboarding\Dpae\DpaeRecord;
use App\Modules\Workforce\Onboarding\HiringFileReadModel;
use App\Modules\Workforce\Onboarding\OnboardingInvitationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** ADR-819 (Company 2.0) — the hiring file as one page : detail + item states + history + participants + revision. */
class HiringFileController
{
    public function show(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $s = new OnboardingInvitationService($company, $request->user());
        $inv = $s->find($id);
        $canSensitive = $request->user()->hasCompanyPermission($company, 'workforce.sensitive_read') || $request->user()->hasCompanyPermission($company, 'members.sensitive_read');
        $detail = HiringFileReadModel::withStates($s->detail($inv, $canSensitive));
        $row = collect($s->index())->firstWhere('id', $inv->id) ?? [];
        $employee = \App\Core\Workforce\Employee::withoutGlobalScopes()->where('company_id', $company->id)->with('jobRole:id,title')->find($inv->employee_id);

        return response()->json($detail + HiringFileReadModel::trail($inv) + [
            'revision' => HiringFileReadModel::revision($inv),
            'bucket' => HiringFileReadModel::bucket($row + ['status' => $detail['status']]),
            'finalized' => (bool) ($row['finalized'] ?? false),
            'job_role' => $employee?->jobRole?->title,
            'hire_date' => $employee?->hire_date?->toDateString(),
            'employee_id' => $inv->employee_id,
            'dpae' => DpaeFormality::state((int) $company->id, $inv->employee_id), // M-D.2 : the manual formality, with its proof
        ]);
    }

    /** M-D.2 — the Company states its DPAE (made on the organisation's service) : the day, the reference, the proof */
    public function recordDpae(Request $request, int $id): JsonResponse
    {
        $company = $request->attributes->get('company');
        $inv = (new OnboardingInvitationService($company, $request->user()))->find($id);
        abort_unless($inv->employee_id, 422, __('hiring_dpae.no_person'));
        $data = $request->validate(['declared_on' => 'required|date_format:Y-m-d', 'reference' => 'nullable|string|max:120', 'note' => 'nullable|string|max:2000',
            'proof' => 'required|file|mimes:'.DpaeFormality::PROOF_MIMES.'|max:10240']);
        try {
            DpaeFormality::record($company, (int) $inv->employee_id, $inv->id, (int) $request->user()->id, $data['declared_on'], $request->file('proof'),
                $data['reference'] ?? null, $data['note'] ?? null);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['dpae' => DpaeFormality::state((int) $company->id, $inv->employee_id)]);
    }

    /** M-D.2 — the proof of one statement of this hiring */
    public function dpaeProof(Request $request, int $id, int $record): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $company = $request->attributes->get('company');
        $inv = (new OnboardingInvitationService($company, $request->user()))->find($id);
        $row = DpaeRecord::query()->where('company_id', $company->id)->where('employee_id', $inv->employee_id)->findOrFail($record);
        abort_unless($row->proof_scanned_at !== null && Storage::disk('local')->exists($row->proof_path), 404); // M-D.2 : never an unanalysed proof

        return Storage::disk('local')->download($row->proof_path, 'dpae-'.$row->id.'.'.pathinfo($row->proof_path, PATHINFO_EXTENSION));
    }
}
