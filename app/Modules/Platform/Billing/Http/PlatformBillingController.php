<?php

namespace App\Modules\Platform\Billing\Http;

use App\Core\Billing\BillingCheckoutSession;
use App\Core\Billing\BillingExpectedConfirmation;
use App\Core\Billing\BillingJobHeartbeat;
use App\Core\Billing\BillingWebhookDeadLetter;
use App\Core\Billing\Invoice;
use App\Core\Billing\ReadModels\ConsolidatedPreviewReadService;
use App\Core\Billing\ReadModels\PlatformBillingReadService;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Platform admin billing read endpoints.
 * Requires view_billing permission (read-only).
 */
class PlatformBillingController
{
    public function invoices(Request $request): JsonResponse
    {
        $filters = $this->sanitizeFilters($request, ['company_id', 'status', 'from', 'to', 'search']);
        $perPage = (int) $request->input('per_page', 20);

        return response()->json(
            PlatformBillingReadService::invoices($filters, $perPage),
        );
    }

    public function invoiceDetail(int $id): JsonResponse
    {
        $invoice = PlatformBillingReadService::invoiceDetail($id);

        if (!$invoice) {
            return response()->json(['message' => 'Invoice not found.'], 404);
        }

        return response()->json(['invoice' => $invoice]);
    }

    /**
     * ADR-632 — « Aperçu consolidé V2 » (read-only) d'une Company, côté Platform. N'écrit rien.
     */
    public function consolidatedPreview(int $companyId): JsonResponse
    {
        $company = Company::find($companyId);

        if (!$company) {
            return response()->json(['message' => 'Company not found.'], 404);
        }

        return response()->json(ConsolidatedPreviewReadService::forCompany($company));
    }

    /** ADR-962.50 (F3) — next due date, contracted amount, planned settlement, state and last attempt (read-only). */
    public function nextDue(int $id): JsonResponse
    {
        $company = Company::find($id);
        if (! $company) {
            return response()->json(['message' => 'Company not found.'], 404);
        }

        return response()->json(\App\Core\Billing\ReadModels\NextDueReadService::forCompany($company));
    }

    public function payments(Request $request): JsonResponse
    {
        $filters = $this->sanitizeFilters($request, ['company_id', 'status']);
        $perPage = (int) $request->input('per_page', 20);

        return response()->json(
            PlatformBillingReadService::payments($filters, $perPage),
        );
    }

    public function creditNotes(Request $request): JsonResponse
    {
        $filters = $this->sanitizeFilters($request, ['company_id', 'status']);
        $perPage = (int) $request->input('per_page', 20);

        return response()->json(
            PlatformBillingReadService::creditNotes($filters, $perPage),
        );
    }

    public function wallets(Request $request): JsonResponse
    {
        $filters = $this->sanitizeFilters($request, ['company_id']);
        $perPage = (int) $request->input('per_page', 20);

        return response()->json(
            PlatformBillingReadService::wallets($filters, $perPage),
        );
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $filters = $this->sanitizeFilters($request, ['status', 'plan_key', 'company_id']);
        $perPage = (int) $request->input('per_page', 20);

        return response()->json(
            PlatformBillingReadService::subscriptions($filters, $perPage),
        );
    }

    public function dunning(Request $request): JsonResponse
    {
        $perPage = (int) $request->input('per_page', 20);

        return response()->json(
            PlatformBillingReadService::dunningInvoices($perPage),
        );
    }

    public function recoveryStatus(): JsonResponse
    {
        $deadLetters = BillingWebhookDeadLetter::where('status', 'pending')->count();

        $stuckCheckouts = BillingCheckoutSession::where('status', 'created')
            ->where('created_at', '<=', now()->subHour())
            ->count();

        $overdueConfirmations = BillingExpectedConfirmation::where('status', 'pending')
            ->where('expected_by', '<=', now())
            ->count();

        // ADR-968.3 — « en relance » = the canonical in_dunning (past due AND in the automatic dunning process) ; the past due
        // and in-recovery counts come from the same source
        $receivables = app(\App\Core\Billing\ReadModels\ReceivablesReadService::class)->snapshot();
        $overdueInvoices = array_sum(array_column($receivables['currencies'], 'in_dunning_count'));

        $pastDueSubs = Subscription::where('status', 'past_due')->count();

        $pendingApprovals = Subscription::where('status', 'pending')->count();

        // ADR-962.58 — money collected beyond what was due, credited to a wallet so it is never lost : NOT a definitive
        // regularisation (refund or keep is a financial decision) — visible to the operator until a human decides.
        $overpayments = \App\Core\Billing\CompanyWalletTransaction::where('source_type', 'overpayment')->count();

        // ADR-962.60 — a bank payment still « processing » after 10 days (SEPA settles within ~5 business days) : its
        // webhook was probably lost. PaymentInFlight keeps blocking any second collection ; this makes it visible so an
        // operator reconciles it with Stripe (the reference is on the payment).
        $stuckProcessing = \App\Core\Billing\Payment::where('status', 'processing')->where('created_at', '<=', now()->subDays(10))->count()
            + \App\Core\Billing\ScheduledDebit::where('status', 'processing')->where('updated_at', '<=', now()->subDays(10))->count();

        $heartbeats = BillingJobHeartbeat::all()->map(fn ($hb) => [
            'job_key' => $hb->job_key,
            'last_status' => $hb->last_status,
            'last_finished_at' => $hb->last_finished_at?->toISOString(),
            'last_error' => $hb->last_error,
        ])->toArray();

        $anomalies = ($deadLetters > 0 ? 1 : 0)
            + ($stuckCheckouts > 0 ? 1 : 0)
            + ($overdueConfirmations > 0 ? 1 : 0)
            + ($overpayments > 0 ? 1 : 0)
            + ($stuckProcessing > 0 ? 1 : 0);

        return response()->json([
            'dead_letters' => $deadLetters,
            'stuck_checkouts' => $stuckCheckouts,
            'overdue_confirmations' => $overdueConfirmations,
            'overdue_invoices' => $overdueInvoices,
            'past_due_invoices' => array_sum(array_column($receivables['currencies'], 'past_due_count')),
            'in_recovery_invoices' => array_sum(array_column($receivables['currencies'], 'in_recovery_count')),
            'past_due_subscriptions' => $pastDueSubs,
            'pending_approvals' => $pendingApprovals,
            'overpayments_to_review' => $overpayments,
            'stuck_processing_payments' => $stuckProcessing,
            'heartbeats' => $heartbeats,
            'anomalies' => $anomalies,
            'status' => $anomalies > 0 ? 'warning' : 'ok',
        ]);
    }

    public function invoicePdf(int $id): Response
    {
        $invoice = Invoice::whereNotNull('finalized_at')
            ->where('id', $id)
            ->with(['lines', 'company', 'parentInvoice', 'annexes', 'creditNotes'])
            ->first();

        if (!$invoice) {
            abort(404, 'Invoice not found.');
        }

        // ADR-848 : the same document as the company downloads (was a degraded copy of the rendering)
        $filename = \App\Core\Billing\Documents\InvoicePdfRenderer::filename($invoice);

        return response(\App\Core\Billing\Documents\InvoicePdfRenderer::render($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    private function sanitizeFilters(Request $request, array $allowed): array
    {
        $filters = $request->only($allowed);

        if (isset($filters['company_id'])) {
            $filters['company_id'] = (int) $filters['company_id'];
        }

        return $filters;
    }

    /**
     * ADR-328 S8: List scheduled SEPA debits for platform admin.
     */
    public function scheduledDebits(Request $request): JsonResponse
    {
        $query = \App\Core\Billing\ScheduledDebit::with([
            'company:id,name,slug',
            'invoice:id,number',
            'paymentProfile:id,label,method_key',
        ])
            ->when($request->input('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->input('from'), fn ($q, $d) => $q->where('debit_date', '>=', $d))
            ->when($request->input('to'), fn ($q, $d) => $q->where('debit_date', '<=', $d))
            ->when($request->input('company_id'), fn ($q, $id) => $q->where('company_id', $id))
            ->orderBy('debit_date');

        return response()->json($query->paginate($request->input('per_page', 25)));
    }
}
