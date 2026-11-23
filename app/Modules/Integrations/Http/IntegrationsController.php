<?php

namespace App\Modules\Integrations\Http;

use App\Core\Automation\WorkflowWebhookSecrets;
use App\Modules\Integrations\Api\ApiClientService;
use App\Modules\Integrations\Api\ApiScopes;
use App\Modules\Integrations\Models\ApiClient;
use App\Modules\Integrations\Models\ApiRequestLog;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Integrations\Models\WebhookSubscription;
use App\Modules\Integrations\Webhooks\WebhookEvents;
use App\Modules\Integrations\Webhooks\WebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** ADR-871 — Company « API & intégrations » (integrations.manage): service accounts, webhooks, connections, journal. */
class IntegrationsController extends Controller
{
    public function __construct(private readonly ApiClientService $clients, private readonly WebhookService $webhooks) {}

    public function index(Request $request): JsonResponse
    {
        $company = $request->attributes->get('company');
        $user = $request->user();
        $since = now()->subDays(30);
        $logs = ApiRequestLog::query()->where('company_id', $company->id)->where('created_at', '>=', $since);

        return response()->json([
            'scopes' => collect(ApiScopes::CATALOG)->map(fn ($d, $k) => ['key' => $k, 'sensitivity' => $d['sensitivity'], 'holdable' => $user->hasCompanyPermission($company, $d['permission'])])->values(),
            'events' => collect(WebhookEvents::CATALOG)->map(fn ($scope, $k) => ['key' => $k, 'holdable' => $user->hasCompanyPermission($company, ApiScopes::CATALOG[$scope]['permission'])])->values(),
            'clients' => ApiClient::query()->where('company_id', $company->id)->with('tokens')->orderByDesc('id')->get()->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'scopes' => $c->scopes, 'status' => $c->status, 'last_used_at' => $c->last_used_at?->toIso8601String(),
                'tokens' => $c->tokens->map(fn ($t) => ['prefix' => $t->prefix.'••••', 'expires_at' => $t->expires_at?->toIso8601String(), 'revoked' => (bool) $t->revoked_at, 'last_used_at' => $t->last_used_at?->toIso8601String()])->values(),
                'inactive_90d' => ! $c->last_used_at || $c->last_used_at->lt(now()->subDays(90)),
            ]),
            'webhooks' => WebhookSubscription::query()->where('company_id', $company->id)->orderByDesc('id')->get()->map(fn ($s) => [
                'id' => $s->id, 'url' => $s->url, 'events' => $s->events, 'status' => $s->status, 'failure_count' => $s->failure_count,
                'secret' => '••••'.substr((string) WorkflowWebhookSecrets::decrypt($s->secret), -4),
                'deliveries' => WebhookDelivery::query()->where('webhook_subscription_id', $s->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            ]),
            'connections' => IntegrationConnection::query()->where('company_id', $company->id)->orderByDesc('id')->get(['id', 'provider_key', 'label', 'status', 'last_success_at']),
            'journal' => [
                'calls_30d' => (clone $logs)->count(), 'errors_30d' => (clone $logs)->where('status', '>=', 400)->count(),
                'recent' => (clone $logs)->orderByDesc('id')->limit(20)->get(['method', 'route', 'status', 'duration_ms', 'request_id', 'created_at', 'api_client_id']),
            ],
            'base_url' => rtrim(config('app.url'), '/').'/api/v1',
            // ADR-879 — overview: what is connected, what ran last, what needs attention (progressive disclosure)
            'providers' => collect(\App\Modules\Integrations\Universal\ProviderCatalog::PROVIDERS)->map(fn ($p, $k) => ['key' => $k, 'name' => $p['name'], 'status' => $p['status'], 'note' => $p['note']])->values(),
            'recent_runs' => \App\Modules\Integrations\Models\IntegrationSyncRun::query()->where('company_id', $company->id)->orderByDesc('id')->limit(8)
                ->get(['id', 'integration_connection_id', 'flow', 'status', 'counts', 'created_at']),
            'attention' => [
                'open_conflicts' => \App\Modules\Integrations\Models\IntegrationSyncConflict::query()->where('company_id', $company->id)->where('status', 'open')->count(),
                'failed_runs_7d' => \App\Modules\Integrations\Models\IntegrationSyncRun::query()->where('company_id', $company->id)->whereIn('status', ['failed', 'partial'])->where('created_at', '>=', now()->subDays(7))->count(),
                'webhooks_failing' => WebhookDelivery::query()->where('company_id', $company->id)->whereIn('status', ['dead', 'blocked'])->count(),
                'inactive_clients' => ApiClient::query()->where('company_id', $company->id)->where('status', 'active')->where(fn ($q) => $q->whereNull('last_used_at')->orWhere('last_used_at', '<', now()->subDays(90)))->count(),
            ],
        ]);
    }

    public function createClient(Request $request): JsonResponse
    {
        $v = $request->validate(['name' => 'required|string|max:100', 'scopes' => 'required|array|min:1', 'scopes.*' => 'string',
            'sensitive_reason' => 'nullable|string|max:300', 'allowed_ips' => 'nullable|array', 'allowed_ips.*' => 'ip']);
        [$client, $token] = $this->clients->create($request->attributes->get('company'), $request->user(), $v['name'], $v['scopes'], $v['sensitive_reason'] ?? null, $v['allowed_ips'] ?? null);

        return response()->json(['client' => ['id' => $client->id, 'name' => $client->name, 'scopes' => $client->scopes], 'token' => $token, 'shown_once' => true], 201);
    }

    public function rotateClient(Request $request, int $id): JsonResponse
    {
        return response()->json(['token' => $this->clients->rotate($this->client($request, $id)), 'shown_once' => true, 'previous_valid_hours' => 24]);
    }

    public function revokeClient(Request $request, int $id): JsonResponse
    {
        $this->clients->revoke($this->client($request, $id));

        return response()->json(['ok' => true]);
    }

    public function createWebhook(Request $request): JsonResponse
    {
        $v = $request->validate(['url' => 'required|string|max:500', 'events' => 'required|array|min:1', 'events.*' => 'string']);
        [$sub, $secret] = $this->webhooks->subscribe($request->attributes->get('company'), $request->user(), $v['url'], $v['events']);

        return response()->json(['webhook' => ['id' => $sub->id, 'url' => $sub->url, 'events' => $sub->events], 'secret' => $secret, 'shown_once' => true], 201);
    }

    public function setWebhookStatus(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['status' => 'required|in:active,paused']);
        $sub = WebhookSubscription::query()->where('company_id', $request->attributes->get('company_id'))->where('id', $id)->firstOrFail();
        $sub->update(['status' => $v['status'], 'failure_count' => $v['status'] === 'active' ? 0 : $sub->failure_count]);

        return response()->json(['ok' => true, 'status' => $sub->status]);
    }

    /** Replay a dead / failed / blocked delivery after the receiver was fixed (traced). */
    public function replay(Request $request, int $deliveryId): JsonResponse
    {
        $d = WebhookDelivery::query()->where('company_id', $request->attributes->get('company_id'))->where('id', $deliveryId)->whereIn('status', ['dead', 'failed', 'blocked'])->firstOrFail();
        $d->update(['status' => 'failed', 'attempt' => 0, 'dead_lettered_at' => null, 'next_retry_at' => now()]);

        return response()->json(['delivery' => $this->webhooks->attempt($d->fresh())->only(['id', 'status', 'status_code', 'error', 'attempt'])]);
    }

    private function client(Request $request, int $id): ApiClient
    {
        return ApiClient::query()->where('company_id', $request->attributes->get('company_id'))->where('id', $id)->firstOrFail();
    }
}
