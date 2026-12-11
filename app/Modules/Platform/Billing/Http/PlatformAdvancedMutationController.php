<?php

namespace App\Modules\Platform\Billing\Http;

use App\Core\Billing\AdminAdvancedMutationService;
use App\Core\Billing\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * ADR-136 D2c: Advanced platform admin invoice mutation endpoints.
 *
 * Requires manage_billing permission (write).
 * Five operations: refund, retry-payment, dunning-transition,
 * credit-note, write-off.
 */
class PlatformAdvancedMutationController
{
    public function __construct(
        private readonly AdminAdvancedMutationService $service,
    ) {}

    public function refund(Request $request, Invoice $invoice): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'],                  // internal (Platform only)
            'public_reason' => ['nullable', 'string', 'max:255'],          // ADR-962.97 — what the company reads
            'destination' => ['nullable', 'in:bank,wallet'],
            'payment_id' => ['nullable', 'integer'],
            'idempotency_key' => ['required', 'string', 'max:191'],
        ]);

        if ((int) $data['amount'] > $invoice->amount) {
            return response()->json(['message' => 'Refund amount exceeds invoice total.'], 422);
        }

        try {
            $result = $this->service->refund($invoice, (int) $data['amount'], $data['reason'], $data['idempotency_key'],
                $data['payment_id'] ?? null, $data['destination'] ?? 'bank', $data['public_reason'] ?? null);

            $status = $result['refund']->status;
            // failed : the provider refused — nothing given back ; requested : outcome unknown, retried with the same key
            $http = $result['replayed'] ? 200 : match ($status) { 'failed', 'canceled' => 409, 'requested' => 202, default => 200 };

            return response()->json([
                'message' => $result['replayed'] ? 'Already processed (idempotent replay).' : 'Refund '.$status.'.',
                'refund' => $result['refund'],
                'credit_note' => $result['credit_note'],
            ], $http);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    /** ADR-962.97 — what each payment of the invoice can still give back, and the refunds already made (refund dialog). */
    public function refundable(Invoice $invoice): JsonResponse
    {
        $payments = \App\Core\Billing\Payment::query()->where('invoice_id', $invoice->id)
            ->whereIn('status', ['succeeded', 'refunded'])->orderBy('id')->get()
            ->map(fn ($p) => ['id' => $p->id, 'provider' => $p->provider, 'status' => $p->status, 'currency' => $p->currency,
                'created_at' => $p->created_at?->toISOString(),
                'bank_refundable' => $p->provider !== 'internal' && (bool) $p->provider_payment_id,
            ] + \App\Core\Billing\PaymentRefundService::allocation($p))->values();

        return response()->json([
            'invoice_status' => $invoice->status,
            'invoice_headroom' => \App\Core\Billing\PaymentRefundService::invoiceHeadroom($invoice),
            'payments' => $payments,
            'refunds' => \App\Core\Billing\PaymentRefund::query()->where('invoice_id', $invoice->id)->orderByDesc('id')
                ->get(['id', 'payment_id', 'amount', 'currency', 'destination', 'status', 'origin', 'reason_internal', 'reason_public', 'failure_code', 'credit_note_id', 'created_at', 'processed_at']),
        ]);
    }

    /** ADR-962.97 addendum — closes a provider contradiction after checking the provider ; the history stays. */
    public function resolveRefundContradiction(Request $request, \App\Core\Billing\PaymentRefund $refund): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        try {
            $refund = app(\App\Core\Billing\PaymentRefundService::class)->resolveContradiction($refund, $data['note'], $request->user('platform')?->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['refund' => $refund->only(['id', 'status', 'contradiction', 'contradiction_resolved_at'])]);
    }

    /** ADR-962.97 addendum 2 — gives back again money the provider returned, reusing the same credit note. */
    public function regularizeRefund(Request $request, \App\Core\Billing\PaymentRefund $refund): JsonResponse
    {
        $data = $request->validate(['idempotency_key' => ['required', 'string', 'max:191']]);
        try {
            $new = app(\App\Core\Billing\PaymentRefundService::class)->regularize($refund, $data['idempotency_key'], $request->user('platform')?->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['refund' => $new], match ($new->status) { 'failed', 'canceled' => 409, 'requested' => 202, default => 200 });
    }

    public function retryPayment(Request $request, Invoice $invoice): JsonResponse
    {
        $request->validate([
            'idempotency_key' => ['required', 'string', 'max:255'],
        ]);

        try {
            $result = $this->service->retryPayment(
                $invoice,
                $request->input('idempotency_key'),
            );

            $messages = [
                'paid' => 'Payment succeeded — invoice is now paid.',
                'retried' => 'Retry scheduled — next attempt queued.',
                'exhausted' => 'Max retries exhausted — invoice marked uncollectible.',
                'skipped' => 'Invoice was not in a retryable state.',
            ];

            return response()->json([
                'message' => $messages[$result['result']] ?? 'Retry processed.',
                'result' => $result['result'],
                'invoice' => $result['invoice'],
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function forceDunningTransition(Request $request, Invoice $invoice): JsonResponse
    {
        $request->validate([
            'target_status' => ['required', 'string', 'in:overdue,uncollectible'],
            'idempotency_key' => ['required', 'string', 'max:255'],
        ]);

        try {
            $result = $this->service->forceDunningTransition(
                $invoice,
                $request->input('target_status'),
                $request->input('idempotency_key'),
            );

            return response()->json([
                'message' => $result['replayed']
                    ? 'Already processed (idempotent replay).'
                    : 'Dunning transition applied.',
                'invoice' => $result['invoice'],
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function issueCreditNote(Request $request, Invoice $invoice): JsonResponse
    {
        $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'],
            'apply_to_wallet' => ['required', 'boolean'],
            'idempotency_key' => ['required', 'string', 'max:255'],
        ]);

        // P0: Guard — credit note amount cannot exceed invoice total
        if ($request->integer('amount') > $invoice->amount) {
            return response()->json(['message' => 'Credit note amount exceeds invoice total.'], 422);
        }

        try {
            $result = $this->service->issueCreditNote(
                $invoice,
                $request->integer('amount'),
                $request->input('reason'),
                $request->boolean('apply_to_wallet'),
                $request->input('idempotency_key'),
            );

            return response()->json([
                'message' => $result['replayed']
                    ? 'Already processed (idempotent replay).'
                    : 'Credit note issued.',
                'credit_note' => $result['credit_note'],
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function writeOff(Request $request, Invoice $invoice): JsonResponse
    {
        $request->validate([
            'idempotency_key' => ['required', 'string', 'max:255'],
        ]);

        try {
            $result = $this->service->writeOff(
                $invoice,
                $request->input('idempotency_key'),
            );

            return response()->json([
                'message' => $result['replayed']
                    ? 'Already processed (idempotent replay).'
                    : 'Invoice written off.',
                'invoice' => $result['invoice'],
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }
}
