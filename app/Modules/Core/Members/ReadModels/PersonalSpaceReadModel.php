<?php

namespace App\Modules\Core\Members\ReadModels;

use App\Core\Documents\DocumentRequest;
use App\Core\Documents\Payslip\PublishedPayslip;
use App\Core\Documents\Services\PersonSubjectResolver;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleGate;
use App\Core\Workforce\Employee;
use App\Modules\Workforce\Signature\ReadModels\MySignatureReadModel;

/**
 * ADR-769 (M7 LOT 3) — « Mon espace » : what the CONNECTED PERSON may use for herself in the
 * CURRENT company. One server answer drives the personal navigation and tells the client which
 * self-service APIs exist, so no screen probes a module that is not there (no decorative 403).
 *
 * Self-service is a relation of OWNERSHIP, never a permission : an owner or an administrator gets
 * here exactly what an ordinary member gets — her own documents, payslips, signatures and, only
 * when an HR record is EXPLICITLY linked to her account (`employee.user_id`), her own employment
 * data. No HR record is ever created or guessed for an account.
 */
class PersonalSpaceReadModel
{
    public static function get(Company $company, User $user): array
    {
        $documents = ModuleGate::isActive($company, 'core.documents');
        $workforce = ModuleGate::isActive($company, 'workforce');
        $signature = ModuleGate::isActive($company, 'workforce_signature');

        // Explicit link only ; an inactive (terminated) record keeps its documents but no live tools.
        $employee = $workforce
            ? Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('user_id', $user->id)->first()
            : null;
        $activeEmployee = $employee && $employee->status === Employee::STATUS_ACTIVE;

        $capabilities = [
            'profile' => true,
            'documents' => $documents,
            'payslips' => $documents,
            'signatures' => $signature,
            'employment' => (bool) $activeEmployee,
            'time_clock' => (bool) $activeEmployee,
            'planning' => $activeEmployee && ModuleGate::isActive($company, 'workforce_planning'),
            'leave' => $activeEmployee && ModuleGate::isActive($company, 'workforce_leave'),
            'hr_documents' => $activeEmployee && ModuleGate::isActive($company, 'workforce_documents'),
            // EMP-FIX-01 (E1) — my professional incidents (and, through them, my discipline facts / letters) : the self route is
            // gated by `use-module,workforce_incidents` ; « Aujourd'hui » mounts the section only when this is true (no 403 toast)
            // R3 — as the server allows them (read, observe, contest) : in post, on leave or suspended
            'work_incidents' => $employee && in_array($employee->status, [Employee::STATUS_ACTIVE, Employee::STATUS_ON_LEAVE, Employee::STATUS_SUSPENDED], true)
                && ModuleGate::isActive($company, 'workforce_incidents'),
            // EMP-FIX-01 (Option A) — a former employee whose access is still authorised READS his own communicable items
            // (incidents, notified sanctions and letters) ; no action (the server refuses every write)
            'work_incidents_readonly' => $employee && $employee->status === Employee::STATUS_TERMINATED && ModuleGate::isActive($company, 'workforce_incidents'),
            // ADR-943 : a former employee (personal access) still reads HER HR documents — the exit documents first
            'exit_documents' => $employee && $employee->status === Employee::STATUS_TERMINATED && ModuleGate::isActive($company, 'workforce_documents'),
        ];

        // MF-2 (M-E J-09) — does the person follow OTHERS' time ? (same perimeter rule as the time controllers : « see all »
        // in the time domain, or direct reports). Someone who only sees their own time is served « Mon espace › Mes heures »
        // rather than the team page. Not a capability of « Mon espace » itself (kept out of `personal_space`).
        $teamTime = $workforce && (\App\Modules\Workforce\Security\WorkforceAccess::viewAllWith(fn (string $p) => $user->hasCompanyPermission($company, $p), 'time')
            || ($employee && Employee::withoutGlobalScopes()->where('company_id', $company->id)->where('manager_id', $employee->id)->exists()));

        // ADR-962.8 (H3) — « Mon espace » is offered when it holds something of the person's own beyond the profile
        // (documents, payslips, signatures, employment, exit documents…) ; the profile alone lives in « Mon compte ».
        $capabilities['personal_space'] = collect($capabilities)->except('profile')->contains(true);
        $capabilities['team_time'] = $teamTime;

        // ADR-982 (D4) — an exceptional archive delivered to them and still downloadable (gone once it expires or is withdrawn) :
        // « Company data » is offered to them too (the menu is a convenience, never a security : the endpoints decide). Not
        // part of « Mon espace ».
        $capabilities['company_data_delivery'] = \App\Core\DataExport\CompanyDataExport::where('company_id', $company->id)
            ->where('origin', \App\Core\DataExport\CompanyDataExport::ORIGIN_EXCEPTIONAL)->where('recipient_user_id', $user->id)
            ->whereIn('status', \App\Core\DataExport\CompanyDataExport::AVAILABLE)->where('expires_at', '>', now())->exists();

        return [
            'company_id' => $company->id,
            'has_employee' => (bool) $employee,
            'employee_id' => $employee?->id,
            'capabilities' => $capabilities,
            'counts' => [
                'document_requests' => $documents ? self::openDocumentRequests($company, $user) : 0,
                'payslips' => $documents ? self::payslipCount($company, $user, $employee) : 0,
                'signatures_to_sign' => $signature ? MySignatureReadModel::toSignCount($company, $user) : 0,
                // ADR-962.11 (H3) — my own draft sheets whose period is over : ready to send (home shortcut)
                'timesheets_to_send' => $activeEmployee ? \App\Core\Workforce\TimesheetPeriod::withoutGlobalScopes()
                    ->where('company_id', $company->id)->where('employee_id', $employee->id)
                    ->where('status', \App\Core\Workforce\TimesheetPeriod::STATUS_DRAFT)
                    // MF-2 — only a sheet that can really be sent (an empty one is HR's to generate) : no counter without action
                    ->whereHas('lines', fn ($q) => $q->withoutGlobalScopes())
                    ->whereDate('period_end', '<', now()->toDateString())->count() : 0,
            ],
        ];
    }

    /** Requests addressed to me that still expect something from me (to provide, or rejected). */
    private static function openDocumentRequests(Company $company, User $user): int
    {
        return DocumentRequest::where('company_id', $company->id)->where('user_id', $user->id)
            ->whereIn('status', [DocumentRequest::STATUS_REQUESTED, DocumentRequest::STATUS_REJECTED, DocumentRequest::STATUS_TO_REPLACE])->count();
    }

    private static function payslipCount(Company $company, User $user, ?Employee $employee): int
    {
        $subjects = PersonSubjectResolver::resolve($company, $user, $employee)['subjects'];

        return PublishedPayslip::where('company_id', $company->id)->current()->whereNull('revoked_at')
            ->where(function ($q) use ($subjects) {
                foreach ($subjects as $s) {
                    $q->orWhere(fn ($w) => $w->where('document_subject_type', $s->type)->where('document_subject_id', $s->id));
                }
            })->count();
    }
}
