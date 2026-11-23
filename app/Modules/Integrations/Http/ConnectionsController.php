<?php

namespace App\Modules\Integrations\Http;

use App\Modules\Integrations\Api\PublicId;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\IntegrationExternalId;
use App\Modules\Integrations\Models\IntegrationSyncConflict;
use App\Modules\Integrations\Models\IntegrationSyncRun;
use App\Modules\Integrations\Universal\ConnectorService;
use App\Modules\Integrations\Universal\ProviderCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/** ADR-871 — Company connections (integrations.manage) + the public, signed inbound endpoint. */
class ConnectionsController extends Controller
{
    public function __construct(private readonly ConnectorService $connector) {}

    public function providers(): JsonResponse
    {
        return response()->json(['providers' => collect(ProviderCatalog::PROVIDERS)->map(fn ($p, $k) => ['key' => $k] + $p)->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $v = $request->validate(['provider_key' => 'required|string|max:40', 'label' => 'required|string|max:100']);
        [$c, $secret] = $this->connector->connect($request->attributes->get('company'), $request->user(), $v['provider_key'], $v['label']);

        return response()->json(['connection' => $c->only(['id', 'provider_key', 'label', 'status']), 'inbound_url' => $this->inboundUrl($c), 'inbound_secret' => $secret, 'shown_once' => true], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $c = $this->connection($request, $id);

        return response()->json([
            'connection' => $c->only(['id', 'provider_key', 'label', 'status', 'last_success_at']) + ['inbound_url' => $this->inboundUrl($c), 'template' => $c->settings['template'] ?? null],
            'links' => IntegrationExternalId::query()->where('integration_connection_id', $c->id)->count(),
            'runs' => IntegrationSyncRun::query()->where('integration_connection_id', $c->id)->orderByDesc('id')->limit(20)->get(['id', 'flow', 'trigger', 'status', 'counts', 'started_at', 'finished_at']),
            'conflicts' => IntegrationSyncConflict::query()->where('integration_connection_id', $c->id)->where('status', 'open')->get(['id', 'resource_type', 'resource_id', 'diff', 'created_at']),
        ]);
    }

    public function setStatus(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['status' => 'required|in:active,paused,revoked']);
        $c = $this->connection($request, $id);
        $c->update(['status' => $v['status']]);

        return response()->json(['status' => $c->status]);
    }

    public function previewExternalIds(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['csv' => 'required|string|max:2000000']);
        $run = $this->connector->previewExternalIds($this->connection($request, $id), $request->user(), $v['csv']);

        return response()->json(['run' => $run->only(['id', 'status', 'counts', 'plan'])], 201);
    }

    public function confirmRun(Request $request, int $id, int $runId): JsonResponse
    {
        $c = $this->connection($request, $id);
        $run = IntegrationSyncRun::query()->where('integration_connection_id', $c->id)->where('id', $runId)->firstOrFail();
        $run = $this->connector->confirmExternalIds($run, $request->user(), (bool) $request->boolean('acknowledge_volume'));

        return response()->json(['run' => $run->only(['id', 'status', 'counts'])]);
    }

    public function exportPayroll(Request $request, int $id): Response
    {
        $v = $request->validate(['period' => ['required', 'regex:/^\d{4}-\d{2}$/']]);
        [$run, $csv] = $this->connector->exportPayrollVariables($this->connection($request, $id), $request->user(), $v['period']);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="variables-paie-'.$v['period'].'.csv"',
            'X-Leezr-Run' => (string) $run->id, 'X-Leezr-Run-Status' => $run->status, 'X-Leezr-Missing-External-Ids' => (string) ($run->counts['missing_external_id'] ?? 0)]);
    }

    public function resolveConflict(Request $request, int $conflictId): JsonResponse
    {
        $v = $request->validate(['resolution' => 'required|in:keep_leezr,take_external']);
        $conflict = IntegrationSyncConflict::query()->where('company_id', $request->attributes->get('company_id'))->where('id', $conflictId)->firstOrFail();

        return response()->json(['conflict' => $this->connector->resolveConflict($conflict, $request->user(), $v['resolution'])->only(['id', 'status', 'resolution'])]);
    }

    /** PUBLIC — signed inbound event (no session): HMAC `Leezr-Signature: t=…,v1=…`, 5 min tolerance, deduplicated. */
    public function inbound(Request $request, string $connection): JsonResponse
    {
        $id = PublicId::decode('con', $connection);
        $c = $id ? IntegrationConnection::query()->withoutGlobalScopes()->where('id', $id)->where('status', '!=', 'revoked')->get()->first() : null;
        if (! $c) {
            return response()->json(['outcome' => 'unknown_connection'], 404);
        }
        [$status, $outcome] = $this->connector->receive($c, $request->getContent(), $request->header('Leezr-Signature'));

        return response()->json(['outcome' => $outcome], $status);
    }

    private function connection(Request $request, int $id): IntegrationConnection
    {
        return IntegrationConnection::query()->where('company_id', $request->attributes->get('company_id'))->where('id', $id)->firstOrFail();
    }

    private function inboundUrl(IntegrationConnection $c): string
    {
        return rtrim(config('app.url'), '/').'/api/public/integrations/'.PublicId::encode('con', $c->id).'/events';
    }
}
