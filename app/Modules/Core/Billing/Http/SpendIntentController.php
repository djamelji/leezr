<?php

namespace App\Modules\Core\Billing\Http;

use App\Core\Billing\SpendIntents\BillingSpendIntent;
use App\Core\Billing\SpendIntents\SpendIntentFulfiller;
use App\Core\Billing\SpendIntents\SpendIntentRefused;
use App\Core\Billing\SpendIntents\SpendIntentService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Billing Lot 6b — immediate settlement of a new spend (docs/bmad/billing-lot6/02-6b-conception.md).
 * accept : the accepted quote (hash) → intent + Payment Element secret ; confirm : the synchronous return (the webhook
 * and the reconciliation task converge on the same fulfiller) ; show : the state, for the interface. Company-scoped.
 */
class SpendIntentController extends Controller
{
    public function acceptModule(Request $request, string $key): JsonResponse
    {
        $data = $request->validate(['quote_hash' => ['required', 'string', 'size:64']]);
        $company = $request->attributes->get('company');

        try {
            $r = SpendIntentService::acceptModuleActivation($company, $key, $data['quote_hash'], $request->user()?->id);
        } catch (SpendIntentRefused $e) {
            return response()->json(['message' => __('billing.spend_intent.'.$e->reason), 'reason' => $e->reason] + $e->data, $e->status);
        } catch (LockTimeoutException) {
            return response()->json(['message' => __('billing.spend_in_progress'), 'reason' => 'spend_in_progress'], 409);
        }

        return response()->json(['intent' => $r['intent']->toClient(), 'client_secret' => $r['client_secret'], 'publishable_key' => $r['publishable_key']], 201);
    }

    /**
     * Lot 6b step 2 — the first period the company's `pending_payment` subscription waits for : its canonical quote,
     * the 6a decision (deferred / wallet → the standard checkout applies) and whether it can be paid now by card.
     */
    /** ADR-964.1 (D) — the held scheduled upgrade : its supplement on the EFFECTIVE period (timing forced immediate). */
    public function awaitingPlanChange(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $held = \App\Core\Billing\ScheduledUpgradeGate::awaiting($company);
        $quote = $held ? \App\Core\Billing\SpendIntents\PlanChangeSpendQuote::for($company, $held->to_plan_key, $held->interval_to, true) : null;
        if ($quote === null) {
            return response()->json(['needed' => false]);
        }
        $decision = \App\Core\Billing\DeferredPaymentPolicy::evaluate($company, $quote['total']);

        return response()->json([
            'needed' => true,
            'quote' => collect($quote)->except(['hash'])->all(), 'quote_hash' => $quote['hash'],
            'expires_at' => $held->proration_snapshot['awaiting_payment']['expires_at'] ?? null,
            'immediate_available' => ! $decision['allowed'] && ! in_array($decision['reason'], \App\Core\Billing\DeferredPaymentPolicy::HARD_BLOCKS, true)
                && SpendIntentService::immediateSettlementAvailable(),
            'message' => $decision['allowed'] ? null : __('billing.first_period_refused.'.$decision['reason']),
        ]);
    }

    public function subscriptionSettlement(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $quote = \App\Core\Billing\SpendIntents\SubscriptionSpendQuote::for($company);
        if ($quote === null) {
            return response()->json(['needed' => false]);
        }
        $decision = \App\Core\Billing\DeferredPaymentPolicy::evaluate($company, $quote['total']);
        $open = BillingSpendIntent::where('company_id', $company->id)->where('kind', 'subscription_period')
            ->where('payload->subscription_id', $quote['subscription_id'])->whereIn('status', array_merge(BillingSpendIntent::OPEN, ['paid']))
            ->latest('id')->first();

        return response()->json([
            'needed' => true,
            'quote' => collect($quote)->except(['hash'])->all(), 'quote_hash' => $quote['hash'],
            'decision' => ['allowed' => $decision['allowed'], 'settlement' => $decision['settlement'], 'reason' => $decision['reason'],
                'message' => $decision['allowed'] ? null : __('billing.first_period_refused.'.$decision['reason'])],
            'immediate_available' => ! $decision['allowed'] && ! in_array($decision['reason'], \App\Core\Billing\DeferredPaymentPolicy::HARD_BLOCKS, true)
                && SpendIntentService::immediateSettlementAvailable(),
            'open_intent' => $open?->toClient(),
        ]);
    }

    public function acceptSubscription(Request $request): JsonResponse
    {
        $data = $request->validate(['quote_hash' => ['required', 'string', 'size:64']]);
        $company = $request->attributes->get('company');

        try {
            $r = SpendIntentService::acceptSubscriptionPeriod($company, $data['quote_hash'], $request->user()?->id);
        } catch (SpendIntentRefused $e) {
            return response()->json(['message' => __('billing.spend_intent.'.$e->reason), 'reason' => $e->reason] + $e->data, $e->status);
        } catch (LockTimeoutException) {
            return response()->json(['message' => __('billing.spend_in_progress'), 'reason' => 'spend_in_progress'], 409);
        }

        return response()->json(['intent' => $r['intent']->toClient(), 'client_secret' => $r['client_secret'], 'publishable_key' => $r['publishable_key']], 201);
    }

    /** Lot 6b step 3 — pay now the supplement of an immediate plan change (402 payment_required of POST /billing/plan-change). */
    public function acceptPlanChange(Request $request): JsonResponse
    {
        $data = $request->validate([
            'quote_hash' => ['required', 'string', 'size:64'],
            'to_plan_key' => ['required', 'string', 'in:'.implode(',', \App\Core\Plans\PlanRegistry::keys())],
            'to_interval' => ['required', 'string', 'in:monthly,yearly'],
        ]);
        $company = $request->attributes->get('company');

        try {
            $r = SpendIntentService::acceptPlanChange($company, $data['to_plan_key'], $data['to_interval'], $data['quote_hash'], $request->user()?->id);
        } catch (SpendIntentRefused $e) {
            return response()->json(['message' => __('billing.spend_intent.'.$e->reason), 'reason' => $e->reason] + $e->data, $e->status);
        } catch (LockTimeoutException) {
            return response()->json(['message' => __('billing.spend_in_progress'), 'reason' => 'spend_in_progress'], 409);
        }

        return response()->json(['intent' => $r['intent']->toClient(), 'client_secret' => $r['client_secret'], 'publishable_key' => $r['publishable_key']], 201);
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $intent = $this->find($request, $id);
        try {
            $intent = SpendIntentFulfiller::sync($intent, 'return');
        } catch (LockTimeoutException) {
            // the webhook is settling it right now : the state is read again by the interface
        }

        return response()->json(['intent' => $intent->fresh()->toClient()]);
    }

    /** ADR-964.2 — the customer closes the payment window : the spend is abandoned when no money can be moving. */
    public function abandon(Request $request, int $id): JsonResponse
    {
        $intent = $this->find($request, $id);
        try {
            $intent = SpendIntentFulfiller::abandon($intent);
        } catch (LockTimeoutException) {
            // being settled right now : the expiry task is the safety net
        }

        return response()->json(['intent' => $intent->fresh()->toClient()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['intent' => $this->find($request, $id)->toClient()]);
    }

    private function find(Request $request, int $id): BillingSpendIntent
    {
        return BillingSpendIntent::where('company_id', $request->attributes->get('company')->id)->findOrFail($id);
    }
}
