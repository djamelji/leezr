<?php

namespace App\Modules\Core\Billing\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;

/**
 * ADR-100 legacy endpoint — closed by ADR-962.93.
 *
 * It wrote company.plan_key directly through BillingProvider::changePlan (null driver) : no subscription, no proration,
 * no invoice, even for a suspended company (the route bypasses the suspension gate for regularisation). Any company
 * administrator could give itself a higher plan for free. The SPA no longer calls it ; a plan change goes through
 * POST /billing/plan-change (preview, timing policy, proration, invoice). Kept as a route so an old client gets a
 * clear 422 instead of a 404.
 */
class CompanyPlanController extends Controller
{
    public function update(): JsonResponse
    {
        throw ValidationException::withMessages(['plan_key' => [__('billing.plan_change_use_flow')]]);
    }
}
