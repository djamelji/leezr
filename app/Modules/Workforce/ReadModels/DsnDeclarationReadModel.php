<?php

namespace App\Modules\Workforce\ReadModels;

use App\Core\Workforce\Dsn\DsnValidator;
use App\Core\Workforce\DsnDeclaration;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Read model for DsnDeclaration queries.
 * All methods are static, read-only — no mutations.
 *
 * Sprint 6.4 — ADR-522, Sprint 6.7 — ADR-525 (enriched)
 *
 * ADR-981 (lot E) — each reader states which declarations it means : the CURRENT one of a run (operational : what to act
 * on, what needs attention, the per-period overview), the full HISTORY (the list, the chain of a run), or ONE declaration
 * by its id (detail, validation, audit — a replaced declaration stays readable). Never a global « current » filter.
 */
class DsnDeclarationReadModel
{
    /**
     * ADR-978 — what a LIST of declarations needs, nothing more : never the declared content (identity, pay, tax of every
     * employee), its validation messages or its files ; the detail serves what one declaration requires.
     */
    public const LIST_COLUMNS = ['id', 'company_id', 'payroll_run_id', 'period_month', 'declaration_type', 'status', 'gateway_status', 'gateway_driver', 'gateway_environment', 'submission_reference', // M-D.1 : transmission_kind
        'payload_hash', 'attempt_count', 'generated_at', 'generated_by', 'exported_at', 'exported_by', 'submitted_at', 'submitted_by',
        'created_at', 'updated_at', 'supersedes_id', 'superseded_at'];

    /** ADR-981 — what the replacement chain of a run shows of each declaration (no content, no file, no validation message) */
    public const CHAIN_COLUMNS = ['id', 'status', 'gateway_status', 'gateway_driver', 'gateway_environment', 'gateway_error_code', 'gateway_error_message', 'payload_hash', 'generated_at',
        'exported_at', 'submitted_at', 'submission_reference', 'supersedes_id', 'superseded_at', 'created_at'];

    /** HISTORY : every declaration, replaced ones included (each says superseded_at) */
    public static function forCompany(int $companyId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = DsnDeclaration::withoutGlobalScopes()
            ->select(self::LIST_COLUMNS)
            ->where('company_id', $companyId)
            ->with(['generatedByUser:id,name', 'exportedByUser:id,name']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['period_month'])) {
            $query->where('period_month', $filters['period_month']);
        }

        return $query->orderByDesc('generated_at')->paginate($perPage);
    }

    /** CURRENT declaration of a run of THIS company (ADR-981 : the company filter was missing) */
    public static function forPayrollRun(int $companyId, int $payrollRunId): ?DsnDeclaration
    {
        return DsnDeclaration::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('payroll_run_id', $payrollRunId)
            ->current()
            ->with(['generatedByUser:id,name'])
            ->first();
    }

    /** CURRENT declaration of a period (the latest generated when several runs declare it) */
    public static function latestForPeriod(int $companyId, string $periodMonth): ?DsnDeclaration
    {
        return DsnDeclaration::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('period_month', $periodMonth)
            ->current()
            ->orderByDesc('generated_at')
            ->first();
    }

    // ── Sprint 6.7 — ADR-525: Operational readiness ──

    /**
     * Failed/rejected dashboard — declarations needing attention.
     */
    public static function failedAndRejected(int $companyId, int $perPage = 15): LengthAwarePaginator
    {
        // CURRENT only : a rejected declaration already replaced no longer needs attention (its history stays readable)
        return DsnDeclaration::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->current()
            ->where(function ($q) {
                $q->where('status', DsnDeclaration::STATUS_REJECTED)
                    ->orWhere(function ($q2) {
                        $q2->where('status', DsnDeclaration::STATUS_DRAFT)
                            ->whereNotNull('validation_errors');
                    });
            })
            ->with(['generatedByUser:id,name', 'exportedByUser:id,name'])
            ->orderByDesc('updated_at')
            ->paginate($perPage);
    }

    /**
     * Latest declaration per period for a company.
     * Returns a collection keyed by period_month.
     */
    public static function latestByCompanyPeriod(int $companyId, ?int $limit = 12): Collection
    {
        return DsnDeclaration::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->current() // ADR-981 : the operational one of each period
            ->orderByDesc('period_month')
            ->orderByDesc('generated_at')
            ->get()
            ->unique('period_month')
            ->take($limit)
            ->values();
    }

    /**
     * Validation summary for a specific declaration.
     * Returns structured array with counts, errors, warnings, employee breakdown.
     */
    public static function validationSummary(int $declarationId): array
    {
        $declaration = DsnDeclaration::withoutGlobalScopes()->find($declarationId);

        if (! $declaration) {
            return ['found' => false];
        }

        $entries = DsnValidator::withoutIdentifierValues($declaration->validation_errors ?? []);
        $errors = array_filter($entries, fn ($e) => ($e['severity'] ?? 'error') === 'error');
        $warnings = array_filter($entries, fn ($e) => ($e['severity'] ?? 'error') === 'warning');

        // Group by category
        $byCategory = [];
        foreach ($entries as $entry) {
            $cat = $entry['category'] ?? 'unknown';
            $byCategory[$cat] = ($byCategory[$cat] ?? 0) + 1;
        }

        // Group by employee
        $byEmployee = [];
        foreach ($entries as $entry) {
            if (! empty($entry['employee_id'])) {
                $eid = $entry['employee_id'];
                $byEmployee[$eid] = ($byEmployee[$eid] ?? 0) + 1;
            }
        }

        return [
            'found' => true,
            'declaration_id' => $declaration->id,
            'status' => $declaration->status,
            'period_month' => $declaration->period_month,
            'payload_hash' => $declaration->payload_hash,
            'error_count' => count($errors),
            'warning_count' => count($warnings),
            'total_entries' => count($entries),
            'by_category' => $byCategory,
            'by_employee' => $byEmployee,
            'entries' => $entries,
        ];
    }

    /**
     * Global statistics for a company's DSN declarations.
     */
    public static function statistics(int $companyId): array
    {
        // ADR-981 — the counts describe the CURRENT declarations (one per run) ; replaced ones are counted apart
        $all = DsnDeclaration::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->get(['id', 'status', 'period_month', 'superseded_at']);
        $declarations = $all->whereNull('superseded_at');

        $byStatus = [];
        foreach ($declarations as $d) {
            $byStatus[$d->status] = ($byStatus[$d->status] ?? 0) + 1;
        }

        return [
            'total' => $declarations->count(),
            'by_status' => $byStatus,
            'latest_period' => $declarations->max('period_month'),
            'earliest_period' => $declarations->min('period_month'),
            'superseded' => $all->count() - $declarations->count(),
        ];
    }

    /**
     * ADR-981 — the replacement chain of a declaration's run (HISTORY), oldest first : every declaration of that company and
     * run, each with the one that replaced it. Minimal columns : the rejection reason and dates, never the content.
     *
     * @return list<array<string, mixed>>
     */
    public static function chain(DsnDeclaration $declaration): array
    {
        $rows = DsnDeclaration::withoutGlobalScopes()
            ->where('company_id', $declaration->company_id)
            ->where('payroll_run_id', $declaration->payroll_run_id)
            ->orderBy('id')
            ->get(self::CHAIN_COLUMNS);
        $successors = $rows->whereNotNull('supersedes_id')->pluck('id', 'supersedes_id');

        return $rows->map(fn (DsnDeclaration $d) => $d->toArray() + [
            'superseded_by' => $successors[$d->id] ?? null,
            'is_current' => $d->superseded_at === null,
        ])->values()->all();
    }

    /**
     * M-D.2 — the declaration's answers and decisions (append-only), and whether its outcome still has to be established.
     *
     * @return array{rows: list<array<string, mixed>>, resolvable: bool, established: ?string}
     */
    public static function returns(DsnDeclaration $declaration): array
    {
        $rows = \App\Core\Workforce\Dsn\DsnGatewayReturn::historyOf($declaration);
        $names = \App\Core\Models\User::query()->whereIn('id', $rows->pluck('actor_id')->filter()->unique())->pluck('name', 'id');

        return [
            'rows' => $rows->map(fn ($r) => ['id' => $r->id, 'kind' => $r->kind, 'late' => $r->late, 'source' => $r->source,
                'gateway_status' => $r->gateway_status, 'decision' => $r->decision, 'reference' => $r->reference, 'note' => $r->note,
                'has_report' => $r->report_path !== null, 'has_proof' => $r->proof_path !== null,
                // M-D.2 : a proof without antivirus verdict (recorded before the analysis) is shown as such, never retained
                'proof_status' => $r->proof_path === null ? null : ($r->proof_scanned_at ? 'clean' : 'not_scanned'),
                'actor' => $r->actor_id ? ($names[$r->actor_id] ?? null) : null, 'received_at' => $r->received_at?->toIso8601String()])->values()->all(),
            'resolvable' => $declaration->outcomeToEstablish(),
            'established' => $declaration->establishedOutcome(),
            'proof_upload_available' => \App\Core\Documents\Scanning\ScannedUpload::available(),
        ];
    }

    /**
     * Full detail for a single declaration (ops/support view).
     */
    public static function detail(int $declarationId): ?DsnDeclaration
    {
        return DsnDeclaration::withoutGlobalScopes()
            ->with([
                'generatedByUser:id,name',
                'exportedByUser:id,name',
                'submittedByUser:id,name',
                'payrollRun:id,period_start,period_end,status,employee_count',
                'successor:id,supersedes_id,status,generated_at', // ADR-981
            ])
            ->find($declarationId);
    }
}
