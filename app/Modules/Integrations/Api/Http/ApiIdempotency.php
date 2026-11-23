<?php

namespace App\Modules\Integrations\Api\Http;

use App\Modules\Integrations\Api\ApiProblem;
use App\Modules\Integrations\Models\ApiIdempotencyKey;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-871 — `Idempotency-Key` is mandatory on every POST of the API v1. The key and the body fingerprint are kept
 * 24 h: the same key with the same body replays the stored response (nothing is created twice); the same key with
 * another body → 422; a concurrent duplicate while the first is still running → 409.
 */
class ApiIdempotency
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->method() !== 'POST') {
            return $next($request);
        }
        $key = trim((string) $request->header('Idempotency-Key'));
        if ($key === '' || strlen($key) > 100) {
            return ApiProblem::make(400, 'Idempotency key required', 'Every POST must carry an Idempotency-Key header (max 100 characters).');
        }
        $client = $request->attributes->get('api_client');
        $hash = hash('sha256', $request->getContent());

        $existing = ApiIdempotencyKey::query()->where('api_client_id', $client->id)->where('key', $key)->where('expires_at', '>', now())->first();
        if ($existing) {
            if (! hash_equals($existing->body_hash, $hash)) {
                return ApiProblem::make(422, 'Idempotency key reused', 'This Idempotency-Key was already used with a different body.');
            }
            if ($existing->response_status === null) {
                return ApiProblem::make(409, 'Request in progress', 'A request with this Idempotency-Key is still being processed.');
            }

            return response($existing->response_body, $existing->response_status, ['Content-Type' => 'application/json', 'Idempotent-Replayed' => 'true']);
        }

        ApiIdempotencyKey::query()->where('api_client_id', $client->id)->where('key', $key)->where('expires_at', '<=', now())->delete();
        try {
            $row = ApiIdempotencyKey::query()->create(['api_client_id' => $client->id, 'key' => $key, 'body_hash' => $hash, 'expires_at' => now()->addDay()]);
        } catch (UniqueConstraintViolationException) {
            return ApiProblem::make(409, 'Request in progress', 'A request with this Idempotency-Key is still being processed.');
        }

        $response = $next($request);
        if ($response->getStatusCode() >= 500) {
            $row->delete(); // a server failure can be retried with the same key
        } else {
            $row->forceFill(['response_status' => $response->getStatusCode(), 'response_body' => $response->getContent()])->save();
        }

        return $response;
    }
}
