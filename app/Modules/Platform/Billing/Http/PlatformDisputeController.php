<?php

namespace App\Modules\Platform\Billing\Http;

use App\Core\Billing\Disputes\BillingDispute;
use App\Core\Billing\Disputes\DisputeClaimWriteOff;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-971 §6 — Platform supervision of payment disputes (view_billing) and the human write-off of a lost dispute's claim
 * (manage_billing). Data only : the dedicated screen belongs to the UX overhaul.
 */
class PlatformDisputeController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['company_id' => ['nullable', 'integer'], 'state' => ['nullable', 'in:open,closed,needs_check,all']]);
        $q = BillingDispute::withoutCompanyScope()->with('movements')->orderByDesc('id')
            ->when($data['company_id'] ?? null, fn ($q, $c) => $q->where('company_id', $c));
        match ($data['state'] ?? 'all') {
            'open' => $q->whereNull('outcome'),
            'closed' => $q->whereNotNull('outcome'),
            'needs_check' => $q->where('needs_provider_check', true),
            default => null,
        };

        return response()->json(['disputes' => $q->limit(200)->get()->map(fn (BillingDispute $d) => self::present($d))->all()]);
    }

    public function show(int $id): JsonResponse
    {
        $d = BillingDispute::withoutCompanyScope()->with(['movements', 'events'])->findOrFail($id);

        return response()->json(['dispute' => self::present($d) + ['history' => $d->events->sortBy('id')->values()->map(fn ($e) => [
            'event_type' => $e->event_type, 'status' => $e->status, 'applied' => $e->applied, 'received_at' => $e->received_at?->toIso8601String(),
        ])->all()]]);
    }

    public function writeOffClaim(Request $request, int $id, DisputeClaimWriteOff $useCase): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $d = BillingDispute::withoutCompanyScope()->findOrFail($id);
        try {
            $r = $useCase->execute($d, (int) $request->user('platform')->id, $data['reason']);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => __('platformBilling.dispute_claim_written_off'), 'replayed' => $r['replayed'],
            'dispute' => self::present($d->fresh('movements'))]);
    }

    private static function present(BillingDispute $d): array
    {
        $m = $d->movements;

        return [
            'id' => $d->id, 'company_id' => $d->company_id, 'payment_id' => $d->payment_id, 'invoice_id' => $d->invoice_id,
            'provider_dispute_id' => $d->provider_dispute_id, 'amount_cents' => $d->amount, 'currency' => $d->currency, 'reason' => $d->reason,
            'status' => $d->status, 'outcome' => $d->outcome, 'evidence_due_by' => $d->evidence_due_by?->toIso8601String(),
            'opened_at' => $d->opened_at?->toIso8601String(), 'closed_at' => $d->closed_at?->toIso8601String(),
            'withdrawn_cents' => (int) $m->where('kind', 'withdrawal')->sum('amount'),
            'reinstated_cents' => (int) $m->where('kind', 'reinstatement')->sum('amount'),
            'fees_cents' => (int) $m->sum('fee'),
            'movements' => $m->sortBy('id')->values()->map(fn ($x) => ['kind' => $x->kind, 'amount_cents' => $x->amount, 'fee_cents' => $x->fee,
                'currency' => $x->currency, 'exchange_rate' => $x->exchange_rate, 'occurred_at' => $x->occurred_at?->toIso8601String()])->all(),
            'needs_provider_check' => (bool) $d->needs_provider_check, 'last_event_at' => $d->last_event_at?->toIso8601String(),
            'claim_written_off_at' => $d->claim_written_off_at?->toIso8601String(), 'claim_write_off_reason' => $d->claim_write_off_reason,
        ];
    }
}
