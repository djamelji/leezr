<?php

namespace App\Modules\Workforce\Payroll\Http;

use App\Core\Workforce\DsnDeclaration;
use App\Core\Workforce\PayrollRun;
use App\Http\Controllers\Controller;
use App\Modules\Workforce\ReadModels\DsnAuditReadModel;
use App\Modules\Workforce\ReadModels\DsnDeclarationReadModel;
use App\Modules\Workforce\Security\PayrollConfidentiality;
use App\Modules\Workforce\UseCases\ExportPayrollDsnUseCase;
use App\Modules\Workforce\UseCases\PollDsnDeclarationUseCase;
use App\Modules\Workforce\UseCases\ResolveDsnOutcomeUseCase;
use App\Modules\Workforce\UseCases\SubmitDsnDeclarationUseCase;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DsnDeclarationController extends Controller
{
    // ── List ─────────────────────────────────────────────────────────
    public function index(Request $request): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');

        $declarations = DsnDeclarationReadModel::forCompany(
            companyId: $companyId,
            filters: [
                'status' => $request->input('status'),
                'period_month' => $request->input('period_month'),
            ],
            perPage: (int) $request->input('per_page', 15),
        );

        return response()->json(PayrollConfidentiality::scrub($declarations, PayrollConfidentiality::canRead($request)));
    }

    // ── Detail ───────────────────────────────────────────────────────
    public function show(Request $request, int $id): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');

        $declaration = DsnDeclaration::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail($id);

        return response()->json(PayrollConfidentiality::scrub([
            'declaration' => DsnDeclarationReadModel::detail($declaration->id),
            'validation_summary' => DsnDeclarationReadModel::validationSummary($declaration->id),
            'audit_history' => DsnAuditReadModel::historyForDeclaration($declaration->id),
            'chain' => DsnDeclarationReadModel::chain($declaration), // ADR-981 : the run's declarations, current and replaced
            'returns' => DsnDeclarationReadModel::returns($declaration), // M-D.2 : answers and decisions, append-only
        ], PayrollConfidentiality::canRead($request)));
    }

    // ── Statistics ───────────────────────────────────────────────────
    public function statistics(Request $request): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');

        return response()->json(DsnDeclarationReadModel::statistics($companyId));
    }

    // ── Gateway capability (honest mode) ─────────────────────────────
    // C3 (ADR-681): exposes the REAL transmission capability so the UI never
    // presents a simulated submit/accept as an official filing.
    public function capability(Request $request): JsonResponse
    {
        $driver = (string) config('workforce.dsn.gateway', 'null');
        $submitEnabled = (bool) config('workforce.dsn.submit_enabled', false);
        $environment = (string) config('workforce.dsn.ne_environment', 'sandbox');

        // Real transmission requires: kill-switch ON + the real gateway + production env.
        $realTransmission = $submitEnabled && $driver === 'net-entreprises' && $environment === 'production';

        $mode = match (true) {
            ! $submitEnabled => 'disabled',       // kill-switch off → NullDsnGateway forced
            $driver === 'null' => 'simulation',   // auto-success, no transmission
            $driver === 'file' => 'file',         // local file copy, no transmission
            $environment !== 'production' => 'sandbox', // net-entreprises test endpoints
            default => 'production',
        };

        return response()->json([
            'driver' => $driver,
            'submit_enabled' => $submitEnabled,
            'environment' => $environment,
            'mode' => $mode,
            'real_transmission' => $realTransmission,
        ]);
    }

    // ── Export DSN from payroll run ──────────────────────────────────
    public function export(Request $request): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');
        $actorId = $request->user()->id;

        $validated = $request->validate([
            'payroll_run_id' => 'required|integer',
        ]);

        $run = PayrollRun::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail($validated['payroll_run_id']);

        try {
            $declaration = app(ExportPayrollDsnUseCase::class)->execute($run, $actorId);
        } catch (\App\Core\Workforce\Dsn\DsnEmployerIdentityException $e) { // ADR-784
            // ADR-785 : every field at stake (SIRET, NAF, address) is now completed in the Company profile.
            return response()->json(['message' => __('dsn.employer_identity_incomplete'), 'code' => 'dsn_employer_identity', 'issues' => $e->issues, 'fix' => \App\Company\Fields\ReadModels\CompanyLegalIdentity::profileLink(array_keys($e->issues))], 422);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(PayrollConfidentiality::scrub($declaration, PayrollConfidentiality::canRead($request)), 201);
    }

    // ── Submit to gateway ───────────────────────────────────────────
    public function submit(Request $request, int $id): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');
        $actorId = $request->user()->id;

        $declaration = DsnDeclaration::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail($id);

        try {
            $declaration = app(SubmitDsnDeclarationUseCase::class)->execute($declaration, $actorId);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(PayrollConfidentiality::scrub($declaration, PayrollConfidentiality::canRead($request)));
    }

    // ── Poll gateway status ─────────────────────────────────────────
    public function poll(Request $request, int $id): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');
        $actorId = $request->user()->id;

        $declaration = DsnDeclaration::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail($id);

        try {
            $result = app(PollDsnDeclarationUseCase::class)->execute($declaration, $actorId);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(PayrollConfidentiality::scrub([
            'declaration' => $result['declaration'],
            'result' => $result['result'],
            'gateway_status' => $result['gateway_status'],
        ], PayrollConfidentiality::canRead($request)));
    }

    // ── M-D.2 : establish the outcome of an uncertain transmission (decision + proof + explanation, audited) ──
    public function resolve(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:received,not_received'],
            'note' => ['required', 'string', 'min:10', 'max:2000'],
            'reference' => ['nullable', 'string', 'max:120'],
            'proof' => ['required', 'file', 'mimes:'.ResolveDsnOutcomeUseCase::PROOF_MIMES, 'max:10240'],
        ]);
        $declaration = DsnDeclaration::withoutGlobalScopes()->where('company_id', $request->attributes->get('company_id'))->findOrFail($id);

        try {
            app(ResolveDsnOutcomeUseCase::class)->resolve($declaration, $request->user()->id, $data['decision'], $request->file('proof'), $data['note'], $data['reference'] ?? null);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['returns' => DsnDeclarationReadModel::returns($declaration)]);
    }

    // ── Validation errors ───────────────────────────────────────────
    public function validationErrors(Request $request, int $id): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');

        DsnDeclaration::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail($id);

        return response()->json(DsnDeclarationReadModel::validationSummary($id));
    }

    // ── Audit history ───────────────────────────────────────────────
    public function history(Request $request, int $id): JsonResponse
    {
        $companyId = $request->attributes->get('company_id');

        DsnDeclaration::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail($id);

        return response()->json(DsnAuditReadModel::historyForDeclaration($id));
    }
}
