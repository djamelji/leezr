<?php

namespace App\Modules\Workforce\Departures\Http;

use App\Core\Workforce\Employee;
use App\Modules\Workforce\Departures\Documents\ExitDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * ADR-943 — /workforce/employees/{id}/exit-documents : the exit documents of the departure (route middleware :
 * `workforce.manage` + perimeter). A document carrying pay (settlement receipt, France Travail) needs
 * `workforce.compensation_read` for its content and its actions ; its validation also `workforce.payroll_validate`.
 */
class ExitDocumentController
{
    public function __construct(private readonly ExitDocumentService $service) {}

    private function employee(Request $request, int $id): Employee
    {
        return Employee::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);
    }

    private function can(Request $request, string $perm): bool
    {
        return $request->user()->hasCompanyPermission($request->attributes->get('company'), $perm);
    }

    private function guard(Request $request, string $kind, bool $validation = false): void
    {
        abort_unless(in_array($kind, ExitDocumentService::KINDS, true), 404);
        if (in_array($kind, ExitDocumentService::EMBEDS_PAY, true)) {
            abort_unless($this->can($request, 'workforce.compensation_read'), 403);
            abort_if($validation && ! $this->can($request, 'workforce.payroll_validate'), 403);
        }
    }

    private function out(Request $request, Employee $e): JsonResponse
    {
        $canPay = $this->can($request, 'workforce.compensation_read');

        return response()->json(['documents' => $this->service->overview($request->attributes->get('company'), $e->fresh(), $canPay),
            'can' => ['see_pay_documents' => $canPay, 'validate_pay_documents' => $canPay && $this->can($request, 'workforce.payroll_validate')]]);
    }

    public function index(Request $request, int $id): JsonResponse
    {
        return $this->out($request, $this->employee($request, $id));
    }

    public function preview(Request $request, int $id, string $kind): JsonResponse
    {
        $this->guard($request, $kind);

        return response()->json(['html' => $this->service->preview($request->attributes->get('company'), $this->employee($request, $id), $kind)]);
    }

    public function generate(Request $request, int $id, string $kind): JsonResponse
    {
        $this->guard($request, $kind);
        $e = $this->employee($request, $id);
        $this->service->generate($request->attributes->get('company'), $e, $kind, $request->user());

        return $this->out($request, $e);
    }

    public function correct(Request $request, int $id, string $kind): JsonResponse
    {
        $this->guard($request, $kind);
        $d = $request->validate(['field' => ['required', 'string', 'max:40'], 'value' => ['required'], 'reason' => ['required', 'string', 'max:500']]);
        $e = $this->employee($request, $id);
        $this->service->correct($e, $kind, $d['field'], $d['value'], $d['reason'], $request->user());

        return $this->out($request, $e);
    }

    public function validateDocument(Request $request, int $id, string $kind): JsonResponse
    {
        $this->guard($request, $kind, true);
        $e = $this->employee($request, $id);
        $this->service->validate($request->attributes->get('company'), $e, $kind, $request->user(), $request->boolean('manual_check_confirmed'));

        return $this->out($request, $e);
    }

    /** ADR-944 — the receipt's payment confirmed by a recorded bank reconciliation (pay right + payroll validation right) */
    public function confirmPayment(Request $request, int $id): JsonResponse
    {
        $this->guard($request, 'settlement_receipt', true);
        $d = $request->validate(['reference' => ['required', 'string', 'max:100'], 'debited_on' => ['required', 'date_format:Y-m-d']]);
        $e = $this->employee($request, $id);
        $this->service->confirmPayment($e, $d['reference'], $d['debited_on'], $request->user());

        return $this->out($request, $e);
    }

    public function handOver(Request $request, int $id, string $kind): JsonResponse
    {
        $this->guard($request, $kind);
        $d = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'method' => ['required', 'string'], 'note' => ['nullable', 'string', 'max:500']]);
        $e = $this->employee($request, $id);
        $this->service->handOver($e, $kind, $d['date'], $d['method'], $d['note'] ?? null, $request->user());

        return $this->out($request, $e);
    }

    public function attachOfficial(Request $request, int $id): JsonResponse
    {
        $this->guard($request, 'unemployment_certificate');
        $type = \App\Core\Documents\DocumentType::where('code', ExitDocumentService::OFFICIAL_TYPE)->first();
        $request->validate(['file' => ['required', ...($type ? \App\Core\Documents\Services\SubjectDocumentUploadService::fileRules($type) : ['file', 'mimes:pdf', 'max:10240'])]]);
        $e = $this->employee($request, $id);
        $this->service->attachOfficial($request->attributes->get('company'), $e, [$request->file('file')], $request->user());

        return $this->out($request, $e);
    }

    public function download(Request $request, int $id, string $kind, int $documentId)
    {
        $this->guard($request, $kind);
        $doc = $this->service->version($this->employee($request, $id), $kind, $documentId);
        $disk = Storage::disk(config('documents.generated_disk', 'local'));
        abort_unless($doc->file_path && $disk->exists($doc->file_path), 404);

        return $disk->download($doc->file_path, "{$kind}-v".($doc->metadata['exit_document']['version'] ?? 1).'.pdf');
    }
}
