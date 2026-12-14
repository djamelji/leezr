<?php

namespace App\Modules\Core\DataExport\Http;

use App\Core\Audit\AuditAction;
use App\Core\Audit\AuditLogger;
use App\Core\Billing\SubscriptionCanceller;
use App\Core\DataExport\CompanyDataExport;
use App\Modules\Core\DataExport\CompanyDataExportService;
use App\Modules\Core\DataExport\CompanyLifecycleReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * ADR-845 (Leezr 4.2 M8) — Company side of the end of relationship : where the company stands, its full data
 * exports (OWNER only, password re-confirmed to request ; temporary, audited download) and undoing a scheduled
 * cancellation. Cancelling itself stays the existing Billing endpoint (cancel-preview → cancel).
 */
class CompanyLifecycleController
{
    public function show(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $owner = $request->user()->isOwnerOf($company);
        $model = CompanyLifecycleReadModel::for($company);
        // P4-a — after the recovery window no new extraction (the archives already requested stay listed and downloadable)
        $canExport = $owner && ($model['closure']['phase'] ?? null) !== \App\Core\Billing\Closure\ContractClosure::CLOSED;

        return response()->json($model + ['can_export' => $canExport, 'exports' => $this->visibleExports($request, $owner)]);
    }

    /** ADR-966.23 — the archives delivered to the requester, without any billing data (no billing right needed) */
    public function deliveries(Request $request): JsonResponse
    {
        return response()->json(['exports' => $this->visibleExports($request, $request->user()->isOwnerOf($request->attributes->get('company')))]);
    }

    /** ADR-846 : the owner sees every export ; another member only the exceptional exports delivered to them */
    private function visibleExports(Request $request, bool $owner): array
    {
        return CompanyDataExport::newestFor($request->attributes->get('company')->id, 10,
            $owner ? null : fn ($q) => $q->where('recipient_user_id', $request->user()->id)->whereIn('status', [...CompanyDataExport::AVAILABLE, CompanyDataExport::EXPIRED, CompanyDataExport::REVOKED]),
            ['requester:id,first_name,last_name', 'recipient:id,first_name,last_name'])->map->summary()->all();
    }

    public function requestExport(Request $request, CompanyDataExportService $service): JsonResponse
    {
        $company = $request->attributes->get('company');
        abort_unless($request->user()->isOwnerOf($company), 403, __('companyExport.owner_only'));
        $request->validate(['password' => ['required', 'string']]);
        if (! Hash::check((string) $request->input('password'), $request->user()->getAuthPassword())) {
            return response()->json(['message' => __('companyExport.password_invalid'), 'errors' => ['password' => [__('companyExport.password_invalid')]]], 422);
        }

        return response()->json(['export' => $service->request($company, $request->user())->summary()], 202);
    }

    // ADR-974.8 (P1c-5.9) : retrieving an archive moved to CompanyDataExportDownloadController (step-up, ticket, verified stream)

    public function undoCancel(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $subscription = SubscriptionCanceller::undoScheduled($company);
        if (! $subscription) {
            return response()->json(['message' => __('companyExport.no_scheduled_cancellation')], 422);
        }
        app(AuditLogger::class)->logCompany($company->id, AuditAction::CANCEL_UNDONE, 'subscription', (string) $subscription->id, [
            'diffBefore' => ['cancel_at_period_end' => true], 'diffAfter' => ['cancel_at_period_end' => false], 'metadata' => ['source' => 'company'],
        ]);

        return response()->json(CompanyLifecycleReadModel::for($company));
    }
}
