<?php

namespace App\Modules\Platform\Billing\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Billing\BillingIdentity;
use App\Core\Models\Company;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ADR-952 (owner decision 2026-12-08) — deferred payment is RESERVED : a Platform user holding `manage_billing`
 * authorises (or withdraws) it per company, with a mandatory reason ; every change is in the Platform audit log
 * (actor, date, before / after, reason). Reading needs `view_billing`. Nothing already invoiced is touched.
 */
class PlatformDeferredPaymentController extends Controller
{
    public function show(int $id): JsonResponse
    {
        $company = Company::findOrFail($id);

        return response()->json(self::state($company));
    }

    public function update(Request $request, int $id, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['allowed' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $company = Company::findOrFail($id);
        $before = (bool) $company->deferred_payment_allowed;
        $company->update(['deferred_payment_allowed' => $data['allowed']]);
        if ($before !== (bool) $data['allowed']) {
            $audit->logPlatform('company.deferred_payment_changed', 'company', (string) $company->id, [
                'severity' => 'warning', 'diffBefore' => ['deferred_payment_allowed' => $before], 'diffAfter' => ['deferred_payment_allowed' => (bool) $data['allowed']],
                'metadata' => ['reason' => $data['reason']],
            ]);
        }

        return response()->json(self::state($company->refresh()));
    }

    private static function state(Company $company): array
    {
        return ['company_id' => $company->id, 'deferred_payment_allowed' => (bool) $company->deferred_payment_allowed,
            'billing_identity_missing' => BillingIdentity::missingFor($company)];
    }
}
