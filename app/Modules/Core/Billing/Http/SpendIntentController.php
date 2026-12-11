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

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['intent' => $this->find($request, $id)->toClient()]);
    }

    private function find(Request $request, int $id): BillingSpendIntent
    {
        return BillingSpendIntent::where('company_id', $request->attributes->get('company')->id)->findOrFail($id);
    }
}
