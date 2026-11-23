<?php

namespace App\Modules\Integrations\Api\Http;

use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleGate;
use App\Modules\Integrations\Api\ApiProblem;
use App\Modules\Integrations\Api\ApiScopes;
use App\Modules\Integrations\Models\ApiRequestLog;
use App\Modules\Integrations\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-871 — the ONLY entry of the public API v1: machine identity (hashed bearer token of an ApiClient, never a
 * user session nor a cookie), the Company is DEDUCED from the identity (a contradictory X-Company-Id → 400), the
 * company context is bound exactly like SetCompanyContext (tenant scopes apply), optional IP allow-list, rate
 * limit per identity and plan (RateLimit-* headers, 429 + Retry-After), and one access-log line per call (no body).
 *
 * Usage: `api.v1:employees:read` — the scope must be granted to the client AND still be backed by the creator's
 * current company permission AND its module must be active (the intersection of the three, re-checked each call).
 */
class ApiAuthenticate
{
    /** Requests per minute per identity, by plan (D-8 proposal — values to arbitrate). */
    public const RATE = ['starter' => 60, 'pro' => 300, 'business' => 1200];

    public function handle(Request $request, Closure $next, string $scope = ''): Response
    {
        $started = microtime(true);
        $request->attributes->set('api_request_id', 'req_'.Str::lower(Str::random(20)));

        $raw = (string) $request->bearerToken();
        $token = $raw !== '' ? ApiToken::query()->where('token_hash', hash('sha256', $raw))->with('client')->first() : null;
        $client = $token?->client;
        if (! $token || ! $client || $token->revoked_at || ($token->expires_at && $token->expires_at->isPast()) || $client->status !== 'active') {
            return ApiProblem::make(401, 'Unauthorized', 'Missing, unknown, expired or revoked API token.');
        }
        $company = Company::query()->where('id', $client->company_id)->first();
        if (! $company || $company->isSuspended()) {
            return ApiProblem::make(403, 'Company unavailable', 'The company of this identity is suspended or closed.');
        }
        if ($request->hasHeader('X-Company-Id') && (string) $request->header('X-Company-Id') !== (string) $company->id) {
            return ApiProblem::make(400, 'Contradictory company', 'The company is deduced from the API identity; do not send X-Company-Id.');
        }
        if ($client->allowed_ips && ! in_array($request->ip(), $client->allowed_ips, true)) {
            return ApiProblem::make(403, 'IP not allowed', 'This identity only accepts calls from its allowed addresses.');
        }

        // bind the tenant exactly like the SPA path (CompanyScope / BelongsToCompany apply)
        $request->attributes->set('company', $company);
        $request->attributes->set('company_id', $company->id);
        $request->attributes->set('api_client', $client);
        app()->instance('company.context', $company);

        if ($scope !== '' && ($why = $this->refuseScope($client, $company, $scope))) {
            return $this->log($request, $client, $company, [$scope], ApiProblem::make(403, 'Insufficient scope', $why), $started);
        }

        $limit = self::RATE[$company->plan_key] ?? self::RATE['starter'];
        $key = 'api-v1:'.$client->id;
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $retry = RateLimiter::availableIn($key);

            return $this->log($request, $client, $company, [$scope], ApiProblem::make(429, 'Too many requests', 'Rate limit reached for this identity.', [],
                ['Retry-After' => (string) $retry, 'RateLimit-Limit' => (string) $limit, 'RateLimit-Remaining' => '0', 'RateLimit-Reset' => (string) $retry]), $started);
        }
        RateLimiter::hit($key, 60);

        $response = $next($request);
        $response->headers->set('RateLimit-Limit', (string) $limit);
        $response->headers->set('RateLimit-Remaining', (string) max(0, RateLimiter::remaining($key, $limit)));
        $response->headers->set('X-Request-Id', (string) $request->attributes->get('api_request_id'));
        $token->forceFill(['last_used_at' => now()])->saveQuietly();
        $client->forceFill(['last_used_at' => now()])->saveQuietly();

        return $this->log($request, $client, $company, [$scope], $response, $started);
    }

    /** The scope is granted, backed by the creator's CURRENT right, and its module is active — or the reason. */
    private function refuseScope($client, Company $company, string $scope): ?string
    {
        if (! ApiScopes::exists($scope) || ! in_array($scope, $client->scopes ?? [], true)) {
            return "This identity does not hold the scope {$scope}.";
        }
        $def = ApiScopes::CATALOG[$scope];
        if (! ModuleGate::isActive($company, $def['module'])) {
            return "The module behind {$scope} is not active for this company.";
        }
        $creator = $client->created_by ? User::query()->where('id', $client->created_by)->first() : null;
        if (! $creator || ! $creator->isMemberOf($company) || ! $creator->hasCompanyPermission($company, $def['permission'])) {
            return "The administrator who created this identity no longer holds the right behind {$scope}.";
        }

        return null;
    }

    private function log(Request $request, $client, Company $company, array $scopes, Response $response, float $started): Response
    {
        try {
            ApiRequestLog::query()->create([
                'company_id' => $company->id, 'api_client_id' => $client->id, 'method' => $request->method(),
                'route' => Str::limit((string) ($request->route()?->uri() ?? $request->path()), 120, ''), 'scopes_used' => array_values(array_filter($scopes)),
                'status' => $response->getStatusCode(), 'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'request_id' => (string) $request->attributes->get('api_request_id'), 'ip' => $request->ip(), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return $response;
    }
}
