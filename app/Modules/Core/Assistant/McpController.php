<?php

namespace App\Modules\Core\Assistant;

use App\Core\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * ADR-872 — Leezr MCP server (Model Context Protocol, JSON-RPC 2.0 over HTTP) for an external assistant, READ / DRAFT
 * only (D-10): authenticated by a public-API service account (`assistant:read`, optionally `assistant:draft`), acting
 * with the rights of the administrator who created it (intersection, re-checked per call by `api.v1`). Exposes level 1
 * tools, and level 2 (drafts in Leezr, applied by a human) only with `assistant:draft`. Level 3 is never exposed.
 * Every call is journaled (channel `mcp`). Revoking the service account cuts the assistant at once.
 */
class McpController
{
    public const PROTOCOL = '2025-06-18';

    public function __invoke(Request $request): JsonResponse|Response
    {
        $client = $request->attributes->get('api_client');
        $creator = User::query()->where('id', $client->created_by)->first();
        $request->setUserResolver(fn () => $creator);
        $request->attributes->set('ai_origin', 'mcp:'.$client->id);
        $levels = in_array('assistant:draft', $client->scopes ?? [], true) ? [1, 2] : [1];

        $msg = $request->json()->all();
        $id = $msg['id'] ?? null;
        $method = (string) ($msg['method'] ?? '');
        if (($msg['jsonrpc'] ?? null) !== '2.0' || $method === '') {
            return $this->error($id, -32600, 'Invalid Request');
        }
        if ($id === null) {
            return response('', 202); // notification (e.g. notifications/initialized)
        }

        return match ($method) {
            'initialize' => $this->result($id, ['protocolVersion' => self::PROTOCOL, 'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'leezr', 'version' => '1.0.0'],
                'instructions' => 'Leezr HR tools. Read tools answer within the rights of the account owner; draft tools only prepare drafts that a person applies in Leezr.']),
            'ping' => $this->result($id, (object) []),
            'tools/list' => $this->result($id, ['tools' => collect(AiToolRegistry::available($request, $levels))->map(fn (AiTool $t) => [
                'name' => $t->name, 'description' => $t->description.($t->level === 2 ? ' (creates a DRAFT in Leezr; a person applies it)' : ''),
                'inputSchema' => ['type' => 'object', 'properties' => (object) collect($t->args)->map(fn ($type) => ['type' => $type])->all()],
                'annotations' => ['readOnlyHint' => $t->level === 1, 'destructiveHint' => false],
            ])->values()]),
            'tools/call' => $this->call($request, $id, (array) ($msg['params'] ?? []), $levels),
            default => $this->error($id, -32601, 'Method not found'),
        };
    }

    private function call(Request $request, $id, array $params, array $levels): JsonResponse
    {
        $res = AiToolRegistry::call($request, (string) ($params['name'] ?? ''), (array) ($params['arguments'] ?? []), 'mcp', $levels);
        $payload = $res['status'] === 'ok' ? $res['result'] : ['refused' => $res['refusal']];

        return $this->result($id, ['content' => [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]], 'isError' => $res['status'] !== 'ok']);
    }

    private function result($id, $result): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function error($id, int $code, string $message): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }
}
