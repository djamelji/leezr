<?php

namespace App\Modules\Workforce\Documents\Security;

use App\Core\Documents\GeneratedDocument;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Modules\Workforce\Security\WorkforceAccess;
use App\Modules\Workforce\Signature\Models\SignatureRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ADR-771 — single authority for OPENING a generated HR document (original or signed version)
 * from the management surfaces. A generated document belongs to exactly one person, reached through
 * its subject (employee, contract → its employee, leave request → its employee).
 *
 *  - scope   : the actor must be allowed to see that person (HR company view, self, direct report) ;
 *  - content : a document that embeds the pay (employment contract, payslip) additionally requires
 *              `workforce.compensation_read` — being allowed to SEE that a contract exists in the
 *              file is not being allowed to read the salary written in it.
 *
 * The person herself goes through her own self-service route (ownership), never through this one.
 */
class GeneratedDocumentAccess
{
    private const EMBEDS_COMPENSATION = ['contract', 'contract_amendment', 'payroll_line', 'payroll_run']; // ADR-885 : un avenant peut porter la rémunération

    /** The employee a generated document is about (null : company-level document). */
    public static function employeeIdOf(GeneratedDocument $document): ?int
    {
        return match ($document->subject_type) {
            'employee' => (int) $document->subject_id,
            'contract' => self::owner(EmploymentContract::class, $document),
            'contract_amendment' => self::owner(\App\Core\Workforce\EmploymentContractAmendment::class, $document), // ADR-885
            'leave_request' => self::owner(LeaveRequest::class, $document),
            default => null,
        };
    }

    public static function embedsCompensation(GeneratedDocument $document): bool
    {
        if (in_array($document->subject_type, self::EMBEDS_COMPENSATION, true)
            || \App\Modules\Workforce\Departures\Documents\ExitDocumentService::carriesPay($document)) { // ADR-943 : settlement receipt, France Travail
            return true;
        }
        if (! $document->exists) {
            return false; // a probe before generation : the template's own check is the generator's (ADR-966.22)
        }
        // ADR-966.22 : a template version rendering pay variables, or whose content cannot be proven, is treated as pay
        $provenance = \App\Modules\Workforce\Documents\Provenance\TemplateProvenance::of($document);

        return \App\Modules\Workforce\Documents\Provenance\TemplateProvenance::isUnknown($provenance) || $provenance['pay'];
    }

    /**
     * ADR-805 — the person the document is about is within the actor's perimeter (registry list / detail) ;
     * ADR-966.21 — and the domain that produced it lets the actor read it : a disciplinary letter is part of its case
     * (DisciplineAccess::canReadCase — never about oneself), an employee perimeter is not enough.
     */
    public static function inScope(Request $request, GeneratedDocument $document): bool
    {
        $employeeId = self::employeeIdOf($document);
        if ($employeeId !== null && ! WorkforceAccess::canViewEmployeeData($request, $employeeId, 'employee')) {
            return false;
        }
        $caseEmployee = self::disciplineCaseEmployee($document);
        if ($caseEmployee === null && $employeeId !== null && $document->exists
            && (\App\Modules\Workforce\Documents\Provenance\TemplateProvenance::of($document)['discipline'] ?? false)) {
            $caseEmployee = $employeeId; // ADR-966.22 : rendering disciplinary variables makes it the discipline's, linked or not
        }

        return $caseEmployee === null || \App\Modules\Workforce\Discipline\Http\DisciplineAccess::canReadCase($request, $caseEmployee);
    }

    /** ADR-966.21 — the person of the disciplinary case a document is a letter of (null : not a disciplinary letter) */
    public static function disciplineCaseEmployee(GeneratedDocument $document): ?int
    {
        $id = DB::table('workforce_discipline_case_documents as d')->join('workforce_discipline_cases as c', 'c.id', '=', 'd.case_id')
            ->where('d.company_id', $document->company_id)->where('c.company_id', $document->company_id)
            ->where('d.generated_document_id', $document->id)->value('c.employee_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * ADR-966.21 — the generated documents of a company a reader must not even see listed (registry SQL filter) :
     * every disciplinary letter for a reader of no case ; the letters about themself for a reader of cases.
     *
     * @return list<int>
     */
    public static function hiddenFromReader(Request $request, int $companyId): array
    {
        $q = DB::table('workforce_discipline_case_documents as d')->join('workforce_discipline_cases as c', 'c.id', '=', 'd.case_id')
            ->where('d.company_id', $companyId)->where('c.company_id', $companyId)->whereNotNull('d.generated_document_id');
        if (\App\Modules\Workforce\Discipline\Http\DisciplineAccess::readsCases($request)) {
            $self = WorkforceAccess::requesterEmployee($request)?->id;
            if ($self === null) {
                return [];
            }
            $q->where('c.employee_id', $self);
        }

        return $q->distinct()->pluck('d.generated_document_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * ADR-966.21 — the documents about a person that are not theirs yet : an exit document not validated (ADR-943), a
     * disciplinary letter only prepared — never recorded as the convocation / notification / cancellation letter
     * actually communicated to them. Single list for their own space and their own download.
     *
     * @return list<int>
     */
    public static function withheldFromPerson(int $companyId, int $employeeId): array
    {
        $letters = DB::table('workforce_discipline_case_documents as d')->join('workforce_discipline_cases as c', 'c.id', '=', 'd.case_id')
            ->where('d.company_id', $companyId)->where('c.employee_id', $employeeId)->whereNotNull('d.generated_document_id')
            ->groupBy('d.generated_document_id')->havingRaw("SUM(CASE WHEN d.kind <> 'prepared_letter' THEN 1 ELSE 0 END) = 0")
            ->pluck('d.generated_document_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique([...\App\Modules\Workforce\Departures\Documents\ExitDocumentService::unreleased($companyId, $employeeId), ...$letters]));
    }

    public static function canOpen(Request $request, GeneratedDocument $document): bool
    {
        if (! self::inScope($request, $document)) {
            return false;
        }

        return ! self::embedsCompensation($document) || WorkforceAccess::canReadCompensation($request);
    }

    /**
     * ADR-966.22 — one never produces what one could not read : a template rendering pay variables needs the pay right,
     * one rendering disciplinary variables the right to read cases. An unknown template code is left to the generator (422).
     */
    public static function canRenderTemplate(Request $request, int $companyId, string $templateCode): bool
    {
        try {
            $template = \App\Core\Documents\Services\DocumentTemplateResolver::resolve($companyId, $templateCode);
        } catch (\Throwable) {
            return true;
        }
        $p = \App\Modules\Workforce\Documents\Provenance\TemplateProvenance::ofTemplate($template);

        return (! $p['pay'] || WorkforceAccess::canReadCompensation($request)) && (! $p['discipline'] || \App\Modules\Workforce\Discipline\Http\DisciplineAccess::readsCases($request));
    }

    /** The signed version of a document : only a COMPLETED request with a sealed file counts. */
    public static function signedRequest(GeneratedDocument $document): ?SignatureRequest
    {
        return SignatureRequest::withoutGlobalScopes()->where('company_id', $document->company_id)
            ->where('generated_document_id', $document->id)->where('status', SignatureRequest::STATUS_COMPLETED)
            ->whereNotNull('signed_document_path')->latest('completed_at')->get()->first();
    }

    private static function owner(string $model, GeneratedDocument $document): ?int
    {
        $id = $model::withoutGlobalScopes()->where('company_id', $document->company_id)->where('id', $document->subject_id)->value('employee_id');

        return $id ? (int) $id : null;
    }
}
