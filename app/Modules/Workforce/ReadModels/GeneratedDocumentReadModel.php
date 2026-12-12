<?php

namespace App\Modules\Workforce\ReadModels;

use App\Core\Documents\GeneratedDocument;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\PayrollLine;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GeneratedDocumentReadModel
{
    /**
     * Paginated list of generated documents for a company.
     *
     * PRODUCT-UX-2 (LOT A2) : filtre collaborateur TRANSVERSAL (résout document→employé quel que soit
     * le type de sujet : employee / contract / leave_request / payroll_line), recherche texte, période.
     * Chaque ligne est enrichie du collaborateur résolu (lecture seule, additive — aucun changement
     * du modèle documentaire). Le filtrage reste borné à la company (tenant) ; l'accès fin par
     * document reste contrôlé au téléchargement (WorkforceAccess).
     */
    public static function forCompany(int $companyId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = GeneratedDocument::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->with(['template:id,code,name,subject_type', 'generatedByUser:id,first_name,last_name']);

        if (! empty($filters['subject_type'])) {
            $query->where('subject_type', $filters['subject_type']);
        }

        if (! empty($filters['subject_id'])) {
            $query->where('subject_id', $filters['subject_id']);
        }

        if (! empty($filters['template_code'])) {
            $query->whereHas('template', fn ($q) => $q->where('code', $filters['template_code']));
        }

        // ADR-773 : le filtre porte sur l'état AFFICHÉ (état réel du moteur de signature), pas sur la
        // colonne projetée — même règle que la colonne, donc pagination et total cohérents.
        if (! empty($filters['signature_status'])) {
            $query->whereRaw(self::realSignatureStateSql().' = ?', [$filters['signature_status']]);
        }

        // Filtre COLLABORATEUR transversal (tous les types de sujet rattachés à l'employé).
        if (! empty($filters['employee_id'])) {
            $empId = (int) $filters['employee_id'];
            $contractIds = EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $empId)->pluck('id')->all();
            $leaveIds = LeaveRequest::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $empId)->pluck('id')->all();
            $lineIds = PayrollLine::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $empId)->pluck('id')->all();
            $amendmentIds = \App\Core\Workforce\EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $companyId)->where('employee_id', $empId)->pluck('id')->all();
            $query->where(function ($q) use ($empId, $contractIds, $leaveIds, $lineIds, $amendmentIds) {
                $q->where(fn ($w) => $w->where('subject_type', 'employee')->where('subject_id', $empId))
                    ->orWhere(fn ($w) => $w->where('subject_type', 'contract')->whereIn('subject_id', $contractIds ?: [0]))
                    ->orWhere(fn ($w) => $w->where('subject_type', 'contract_amendment')->whereIn('subject_id', $amendmentIds ?: [0]))
                    ->orWhere(fn ($w) => $w->where('subject_type', 'leave_request')->whereIn('subject_id', $leaveIds ?: [0]))
                    ->orWhere(fn ($w) => $w->where('subject_type', 'payroll_line')->whereIn('subject_id', $lineIds ?: [0]));
            });
        }

        // ADR-805 — PÉRIMÈTRE du lecteur (null = vue RH complète) : les documents rattachés à une personne
        // (employé, contrat, congé, bulletin) ne sont listés que pour les personnes visibles ; les documents
        // d'entreprise suivent la règle d'ouverture (GeneratedDocumentAccess). Même autorité que le téléchargement.
        if (array_key_exists('employee_ids', $filters) && $filters['employee_ids'] !== null) {
            $ids = array_map('intval', $filters['employee_ids']) ?: [0];
            $contractIds = EmploymentContract::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('employee_id', $ids)->pluck('id')->all();
            $leaveIds = LeaveRequest::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('employee_id', $ids)->pluck('id')->all();
            $amendmentIds = \App\Core\Workforce\EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('employee_id', $ids)->pluck('id')->all(); // ADR-885
            // Exactement les sujets que GeneratedDocumentAccess::employeeIdOf rattache à une personne ; les bulletins
            // (payroll_*) relèvent de la confidentialité de la rémunération (PayrollConfidentiality), pas du périmètre.
            $query->where(function ($q) use ($ids, $contractIds, $leaveIds, $amendmentIds) {
                $q->whereNotIn('subject_type', ['employee', 'contract', 'contract_amendment', 'leave_request'])
                    ->orWhere(fn ($w) => $w->where('subject_type', 'employee')->whereIn('subject_id', $ids))
                    ->orWhere(fn ($w) => $w->where('subject_type', 'contract_amendment')->whereIn('subject_id', $amendmentIds ?: [0]))
                    ->orWhere(fn ($w) => $w->where('subject_type', 'contract')->whereIn('subject_id', $contractIds ?: [0]))
                    ->orWhere(fn ($w) => $w->where('subject_type', 'leave_request')->whereIn('subject_id', $leaveIds ?: [0]));
            });
        }

        // ADR-966.21 — documents the reader may not see at all (disciplinary letters outside their rights)
        if (! empty($filters['hidden_ids'])) {
            $query->whereNotIn('id', $filters['hidden_ids']);
        }

        // Recherche texte : nom/code du modèle ou chemin de fichier (colonnes réelles uniquement).
        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($term) {
                $q->where('file_path', 'like', $term)
                    ->orWhereHas('template', fn ($t) => $t->where('name', 'like', $term)->orWhere('code', 'like', $term));
            });
        }

        // Période (sur la date de génération).
        if (! empty($filters['date_from'])) {
            $query->whereDate('generated_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('generated_at', '<=', $filters['date_to']);
        }

        $paginator = $query->orderByDesc('generated_at')->orderByDesc('id')->paginate($perPage); // ADR-969.8 — unique tiebreak : equal instants paged twice or never on MySQL

        // Enrichissement collaborateur par PAGE (batch, pas de N+1).
        self::attachEmployees($paginator->getCollection(), $companyId);
        self::applyRealSignatureState($paginator->getCollection(), $companyId);
        // ADR-970.2 — a disciplinary letter states whether it is an internal project or communicated (and when)
        $communication = \App\Modules\Workforce\Discipline\DisciplineLetterCommunication::forDocuments($companyId, $paginator->getCollection()->pluck('id')->all());
        $paginator->getCollection()->each(fn ($d) => $d->setAttribute('communication', $communication[$d->id] ?? null));

        return $paginator;
    }

    /**
     * Résout et attache le collaborateur (id + nom) à chaque document de la page, tous types de
     * sujet confondus. Lecture seule, en lot.
     */
    private static function attachEmployees(Collection $docs, int $companyId): void
    {
        if ($docs->isEmpty()) {
            return;
        }
        $byType = $docs->groupBy('subject_type');
        $docToEmp = []; // document_id => employee_id

        // employee : subject_id EST l'employee_id
        foreach ($byType->get('employee', collect()) as $d) {
            $docToEmp[$d->id] = (int) $d->subject_id;
        }
        // contract / leave_request / payroll_line : résolution subject_id -> employee_id
        $resolvers = [
            'contract' => EmploymentContract::class,
            'contract_amendment' => \App\Core\Workforce\EmploymentContractAmendment::class,
            'leave_request' => LeaveRequest::class,
            'payroll_line' => PayrollLine::class,
        ];
        foreach ($resolvers as $type => $model) {
            $ids = $byType->get($type, collect())->pluck('subject_id')->unique()->filter()->all();
            if (! $ids) {
                continue;
            }
            $map = $model::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $ids)->pluck('employee_id', 'id');
            foreach ($byType->get($type, collect()) as $d) {
                if (isset($map[$d->subject_id])) {
                    $docToEmp[$d->id] = (int) $map[$d->subject_id];
                }
            }
        }

        $empIds = array_values(array_unique(array_filter($docToEmp)));
        $names = $empIds
            ? Employee::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $empIds)
                ->get(['id', 'first_name', 'last_name'])->mapWithKeys(fn ($e) => [$e->id => trim($e->first_name.' '.$e->last_name)])
            : collect();

        foreach ($docs as $d) {
            $empId = $docToEmp[$d->id] ?? null;
            $d->setAttribute('employee_id', $empId);
            $d->setAttribute('employee_name', $empId ? ($names[$empId] ?? null) : null);
        }
    }

    /**
     * Get all generated documents for a specific subject.
     */
    public static function forSubject(string $subjectType, int $subjectId, int $companyId): Collection
    {
        return GeneratedDocument::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->with(['template:id,code,name', 'generatedByUser:id,first_name,last_name'])
            ->orderByDesc('generated_at')->orderByDesc('id')
            ->get();
    }

    /**
     * Get all generated documents for an employee (across all subject types).
     */
    public static function forEmployee(int $employeeId, int $companyId): Collection
    {
        // Direct employee docs
        $employeeDocs = GeneratedDocument::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('subject_type', 'employee')
            ->where('subject_id', $employeeId)
            ->with(['template:id,code,name'])
            ->get();

        // Contract docs
        $contractIds = \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()
            ->where('employee_id', $employeeId)
            ->where('company_id', $companyId)
            ->pluck('id');

        // ADR-885 — contract AND amendment documents of this person in one query (amendments through a subquery)
        $contractDocs = GeneratedDocument::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where(fn ($q) => $q->where(fn ($c) => $c->where('subject_type', 'contract')->whereIn('subject_id', $contractIds))
                ->orWhere(fn ($a) => $a->where('subject_type', 'contract_amendment')->whereIn('subject_id', \App\Core\Workforce\EmploymentContractAmendment::withoutGlobalScopes()->select('id')->where('company_id', $companyId)->where('employee_id', $employeeId))))
            ->with(['template:id,code,name'])
            ->get();

        // Leave request docs
        $leaveIds = \App\Core\Workforce\LeaveRequest::withoutGlobalScopes()
            ->where('employee_id', $employeeId)
            ->where('company_id', $companyId)
            ->pluck('id');

        $leaveDocs = GeneratedDocument::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('subject_type', 'leave_request')
            ->whereIn('subject_id', $leaveIds)
            ->with(['template:id,code,name'])
            ->get();

        return self::applyRealSignatureState($employeeDocs->merge($contractDocs)->merge($leaveDocs), $companyId)
            ->sortByDesc('generated_at')
            ->values();
    }

    /**
     * ADR-772 — the signature state SHOWN for a document is the real state of the signature engine,
     * not the `signature_status` column (a projection that is only written on send and on completion,
     * so a declined, expired or cancelled request stayed « pending » in the registry forever).
     *
     *   signed    : a request is COMPLETED and sealed ;
     *   pending   : the latest request is in progress ;
     *   declined / expired / cancelled / failed : state of the latest request ;
     *   otherwise : the stored value (documents signed outside the engine keep their manual status).
     *
     * Read-side only : nothing is saved, and the HR contract is never touched.
     */
    public static function realSignatureState(GeneratedDocument $doc, ?\App\Modules\Workforce\Signature\Models\SignatureRequest $latest, bool $hasSealedSignature): string
    {
        if ($hasSealedSignature) {
            return GeneratedDocument::SIGNATURE_SIGNED;
        }

        return self::REQUEST_STATE[$latest?->status] ?? (string) $doc->signature_status;
    }

    /**
     * ADR-773 — THE rule, written once : state of the latest (non-draft) signature request → state
     * shown for the document. `realSignatureState()` (display) and `realSignatureStateSql()` (filter,
     * counters, pagination) are both derived from this table, so they cannot diverge.
     */
    public const REQUEST_STATE = [
        'pending' => 'pending',
        'partially_signed' => 'in_progress',
        'declined' => 'declined',
        'expired' => 'expired',
        'cancelled' => 'cancelled',
        'failed' => 'failed',
    ];

    /** SQL expression of the SAME rule, for the documents table `generated_documents` (tenant filter is the caller's). */
    public static function realSignatureStateSql(): string
    {
        $docs = (new GeneratedDocument)->getTable();
        $req = (new \App\Modules\Workforce\Signature\Models\SignatureRequest)->getTable();
        $ofDoc = "r.generated_document_id = {$docs}.id and r.company_id = {$docs}.company_id";
        $latest = "(select r.status from {$req} r where {$ofDoc} and r.status <> 'draft' order by r.id desc limit 1)";
        $sealed = "exists (select 1 from {$req} r where {$ofDoc} and r.status = 'completed' and r.signed_document_path is not null)";

        $cases = '';
        foreach (self::REQUEST_STATE as $requestStatus => $state) {
            $cases .= " when {$latest} = '{$requestStatus}' then '{$state}'";
        }

        return "(case when {$sealed} then '".GeneratedDocument::SIGNATURE_SIGNED."'{$cases} else {$docs}.signature_status end)";
    }

    /** Sets the real signature state on a page of documents (one query, in memory, never saved). */
    public static function applyRealSignatureState(Collection $docs, int $companyId): Collection
    {
        if ($docs->isEmpty()) {
            return $docs;
        }
        $requests = \App\Modules\Workforce\Signature\Models\SignatureRequest::withoutGlobalScopes()->where('company_id', $companyId)
            ->whereIn('generated_document_id', $docs->pluck('id'))->where('status', '!=', 'draft')->orderBy('id')
            ->get(['id', 'generated_document_id', 'status', 'signed_document_path'])->groupBy('generated_document_id');

        foreach ($docs as $doc) {
            $ofDoc = $requests->get($doc->id, collect());
            $sealed = $ofDoc->contains(fn ($r) => $r->status === 'completed' && $r->signed_document_path !== null);
            $doc->setAttribute('signature_status', self::realSignatureState($doc, $ofDoc->last(), $sealed));
        }

        return $docs;
    }

    /**
     * ADR-771 — the generated documents of a person as shown in her FILE : one row per document
     * (most recent first), its signature state and, once a signature is really finalised, the
     * signed version at the same place. Metadata only — never the generation snapshot.
     *
     * @param  callable(GeneratedDocument): bool  $canOpen
     */
    public static function fileOf(int $companyId, int $employeeId, callable $canOpen, array $hidden = []): array
    {
        $docs = self::forEmployee($employeeId, $companyId)->whereNotIn('id', $hidden)->values();
        $requests = \App\Modules\Workforce\Signature\Models\SignatureRequest::withoutGlobalScopes()->where('company_id', $companyId)
            ->whereIn('generated_document_id', $docs->pluck('id'))->orderBy('id')->get()->groupBy('generated_document_id');

        $communication = \App\Modules\Workforce\Discipline\DisciplineLetterCommunication::forDocuments($companyId, $docs->pluck('id')->all()); // ADR-970.2

        return $docs->sortByDesc(fn ($d) => [$d->generated_at?->getTimestamp(), $d->id])->values()->map(function (GeneratedDocument $d) use ($requests, $canOpen, $communication) {
            $last = $requests->get($d->id)?->last();
            $signed = \App\Modules\Workforce\Documents\Security\GeneratedDocumentAccess::signedRequest($d);

            return [
                'id' => $d->id,
                'label' => $d->template?->name ?? 'Document',
                'template_code' => $d->template?->code,
                'subject_type' => $d->subject_type,
                'contract_id' => $d->subject_type === 'contract' ? (int) $d->subject_id : null,
                'generated_at' => $d->generated_at?->toIso8601String(),
                // État de signature VRAI, lu sur les demandes : « signé » seulement si une demande est
                // complétée et scellée ; un refus, une expiration ou une annulation ne restent pas « en
                // attente » (la colonne du document n'est qu'une projection, non mise à jour dans ces cas).
                'signature_status' => self::realSignatureState($d, $last, $signed !== null),
                'signature_request' => $last ? ['id' => $last->id, 'status' => $last->status] : null,
                'signed' => ['available' => $signed !== null, 'signature_request_id' => $signed?->id, 'completed_at' => $signed?->completed_at?->toIso8601String()],
                'can_download' => (bool) $canOpen($d),
                'communication' => $communication[$d->id] ?? null,
            ];
        })->all();
    }

    /**
     * Statistics for a company's generated documents.
     */
    public static function statistics(int $companyId): array
    {
        // ADR-773 : compteurs sur l'état réel (même règle que la colonne et le filtre). L'état est
        // calculé par ligne dans une sous-requête, puis agrégé (compatible ONLY_FULL_GROUP_BY).
        $rows = GeneratedDocument::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->selectRaw('subject_type, '.self::realSignatureStateSql().' as signature_status');
        $docs = DB::query()->fromSub($rows, 'd')
            ->selectRaw('subject_type, signature_status, COUNT(*) as count')
            ->groupBy('subject_type', 'signature_status')
            ->get();

        $bySubject = [];
        $bySignature = [];
        $total = 0;

        foreach ($docs as $row) {
            $bySubject[$row->subject_type] = ($bySubject[$row->subject_type] ?? 0) + $row->count;
            $bySignature[$row->signature_status] = ($bySignature[$row->signature_status] ?? 0) + $row->count;
            $total += $row->count;
        }

        return [
            'total' => $total,
            'by_subject_type' => $bySubject,
            'by_signature_status' => $bySignature,
        ];
    }

    /**
     * Get all payslip drafts for a PayrollRun (via its lines).
     */
    public static function forPayrollRun(int $payrollRunId, int $companyId): Collection
    {
        $lineIds = \App\Core\Workforce\PayrollLine::withoutGlobalScopes()
            ->where('payroll_run_id', $payrollRunId)
            ->where('company_id', $companyId)
            ->pluck('id');

        return GeneratedDocument::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('subject_type', 'payroll_line')
            ->whereIn('subject_id', $lineIds)
            ->with(['template:id,code,name', 'generatedByUser:id,first_name,last_name'])
            ->orderByDesc('generated_at')->orderByDesc('id')
            ->get();
    }
}
