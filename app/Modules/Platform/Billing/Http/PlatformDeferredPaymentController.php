<?php

namespace App\Modules\Platform\Billing\Http;

use App\Core\Audit\AuditLogger;
use App\Core\Billing\BillingIdentity;
use App\Core\Billing\DeferredPaymentPolicy;
use App\Core\Models\Company;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ADR-952 / Billing Lot 6a — the deferred-payment override of ONE company : inherit the general policy, allow (skips
 * the ordinary criteria, never the absolute blocks nor the limit) or deny ; optionally its own outstanding limit.
 * Writing needs `manage_billing` and a reason ; every change is in the Platform audit log (actor, date, before /
 * after, reason). Reading (`view_billing`) also returns the decision of the moment and its reason, the outstanding and
 * the limit. Nothing already invoiced is touched. The legacy `allowed` boolean is still accepted (true = allow,
 * false = inherit) and the boolean column is kept in step for one version.
 */
class PlatformDeferredPaymentController extends Controller
{
    public function show(int $id): JsonResponse
    {
        return response()->json(self::state(Company::findOrFail($id)));
    }

    public function update(Request $request, int $id, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'override' => ['required_without:allowed', 'string', Rule::in(DeferredPaymentPolicy::OVERRIDES)],
            'allowed' => ['required_without:override', 'boolean'],
            'max_outstanding_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $override = $data['override'] ?? ($data['allowed'] ? 'allow' : 'inherit');
        $company = Company::findOrFail($id);

        // under the company's spend lock : a spend being decided completes on the settings it read ; the next one
        // reads these (Billing Lot 6a §16)
        return DeferredPaymentPolicy::spendLock($company, fn () => $this->updateLocked($data, $override, Company::findOrFail($id), $audit));
    }

    private function updateLocked(array $data, string $override, Company $company, AuditLogger $audit): JsonResponse
    {
        $before = self::stored($company);
        $company->update(['deferred_payment_override' => $override, 'deferred_payment_allowed' => $override === 'allow']
            + (array_key_exists('max_outstanding_cents', $data) ? ['deferred_max_outstanding_cents' => $data['max_outstanding_cents']] : []));
        $after = self::stored($company->refresh());

        if ($before !== $after) {
            $audit->logPlatform('company.deferred_payment_changed', 'company', (string) $company->id, [
                'severity' => 'warning', 'diffBefore' => $before, 'diffAfter' => $after, 'metadata' => ['reason' => $data['reason']],
            ]);
        }

        return response()->json(self::state($company));
    }

    private static function stored(Company $company): array
    {
        return ['deferred_payment_allowed' => (bool) $company->deferred_payment_allowed,
            'deferred_payment_override' => $company->deferred_payment_override ?? 'inherit',
            'deferred_max_outstanding_cents' => $company->deferred_max_outstanding_cents];
    }

    private static function state(Company $company): array
    {
        $decision = DeferredPaymentPolicy::evaluate($company, 0);

        return ['company_id' => $company->id, 'deferred_payment_allowed' => (bool) $company->deferred_payment_allowed,
            'override' => $company->deferred_payment_override ?? 'inherit',
            'max_outstanding_cents' => $company->deferred_max_outstanding_cents,
            'billing_identity_missing' => BillingIdentity::missingFor($company),
            'decision' => ['deferred' => $decision['deferred'], 'reason' => $decision['reason'], 'mode' => $decision['mode'],
                'limit_cents' => $decision['limit_cents'], 'unlimited' => $decision['unlimited'],
                'outstanding' => $decision['outstanding'], 'due_days' => $decision['due_days']]];
    }
}
