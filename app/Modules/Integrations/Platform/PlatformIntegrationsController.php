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
    /** available = enabled with its API base, key and webhook secret ; otherwise not configured (dev-only internal signature remains). */
    private static function externalSignature(): array
    {
        $c = (array) config('signature.external', []);
        $complete = ! empty($c['api_base']) && ! empty($c['api_key']) && ! empty($c['webhook_secret']);

        return ['key' => 'external_signature', 'status' => ! empty($c['enabled']) && $complete ? 'available' : 'not_configured',
            'certified' => (bool) ($c['certified'] ?? false), 'levels' => array_values((array) ($c['levels'] ?? []))];
    }

    public function __invoke(): JsonResponse
    {
        $week = now()->subDays(7);

        return response()->json([
            'providers' => collect(ProviderCatalog::PROVIDERS)->map(fn ($p, $k) => ['key' => $k, 'name' => $p['name'], 'status' => $p['status'], 'note' => $p['note'],
                'connections' => IntegrationConnection::query()->withoutGlobalScopes()->where('provider_key', $k)->where('status', '!=', 'revoked')->count()])->values(),
            // ADR-897 — Platform services that need credentials : their REAL state (never a secret, never a URL)
            'services' => [self::externalSignature(), ['key' => 'sms', 'status' => 'not_delivered'], ['key' => 'whatsapp', 'status' => 'not_delivered'], ['key' => 'certified_email', 'status' => 'not_delivered']],
            // ADR-897 — the quotas the code actually enforces (per plan)
            'quotas' => ['api_requests_per_minute' => \App\Modules\Integrations\Api\Http\ApiAuthenticate::RATE, 'service_accounts' => \App\Modules\Integrations\Api\ApiClientService::MAX_CLIENTS],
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
