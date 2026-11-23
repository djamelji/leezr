<?php

namespace App\Modules\Integrations\Api;

use Illuminate\Http\JsonResponse;

/** ADR-871 — RFC 9457 problem details (`application/problem+json`), with the request id. */
final class ApiProblem
{
    public static function make(int $status, string $title, string $detail = '', array $errors = [], array $headers = []): JsonResponse
    {
        $body = array_filter([
            'type' => 'https://leezr.com/problems/'.str_replace(' ', '-', strtolower($title)),
            'title' => $title, 'status' => $status, 'detail' => $detail ?: null,
            'errors' => $errors ?: null, 'request_id' => request()->attributes->get('api_request_id'),
        ], fn ($v) => $v !== null);

        return response()->json($body, $status, $headers + ['Content-Type' => 'application/problem+json']);
    }
}
