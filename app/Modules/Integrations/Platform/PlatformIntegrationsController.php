<?php

namespace App\Modules\Integrations\Platform;

use App\Modules\Integrations\Models\ApiClient;
use App\Modules\Integrations\Models\ApiRequestLog;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\IntegrationSyncRun;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Integrations\Universal\ProviderCatalog;
use Illuminate\Http\JsonResponse;

/**
 * ADR-871 — Platform governance of integrations (doc 24): provider catalogue with its REAL state and supervision
 * COUNTERS only — never HR data, never a Company's payloads, URLs or secrets.
 */
class PlatformIntegrationsController
{
    public function __invoke(): JsonResponse
    {
        $week = now()->subDays(7);

        return response()->json([
            'providers' => collect(ProviderCatalog::PROVIDERS)->map(fn ($p, $k) => ['key' => $k, 'name' => $p['name'], 'status' => $p['status'], 'note' => $p['note'],
                'connections' => IntegrationConnection::query()->withoutGlobalScopes()->where('provider_key', $k)->where('status', '!=', 'revoked')->count()])->values(),
            'counters' => [
                'companies_with_api' => ApiClient::query()->withoutGlobalScopes()->where('status', 'active')->distinct('company_id')->count('company_id'),
                'active_service_accounts' => ApiClient::query()->withoutGlobalScopes()->where('status', 'active')->count(),
                'api_calls_7d' => ApiRequestLog::query()->withoutGlobalScopes()->where('created_at', '>=', $week)->count(),
                'api_errors_7d' => ApiRequestLog::query()->withoutGlobalScopes()->where('created_at', '>=', $week)->where('status', '>=', 500)->count(),
                'webhooks_dead' => WebhookDelivery::query()->withoutGlobalScopes()->where('status', 'dead')->count(),
                'webhooks_blocked' => WebhookDelivery::query()->withoutGlobalScopes()->where('status', 'blocked')->count(),
                'sync_runs_failed_7d' => IntegrationSyncRun::query()->withoutGlobalScopes()->where('created_at', '>=', $week)->whereIn('status', ['failed', 'partial'])->count(),
            ],
        ]);
    }
}
