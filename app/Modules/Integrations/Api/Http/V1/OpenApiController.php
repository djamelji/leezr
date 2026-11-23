<?php

namespace App\Modules\Integrations\Api\Http\V1;

use App\Modules\Integrations\Api\ApiScopes;
use Illuminate\Http\JsonResponse;

/** ADR-871 — OpenAPI 3.1 of the public API v1 (only implemented routes; public, no secret). */
class OpenApiController
{
    public function __invoke(): JsonResponse
    {
        $list = fn (string $summary, string $scope, array $extra = []) => ['get' => ['summary' => $summary, 'security' => [['bearer' => [$scope]]],
            'parameters' => array_merge([['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string']], ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => 500]],
                ['name' => 'updated_since', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date-time']]], $extra),
            'responses' => ['200' => ['description' => 'A page (`data`, `next_cursor`)'], '401' => ['$ref' => '#/components/responses/Problem'], '403' => ['$ref' => '#/components/responses/Problem'], '429' => ['$ref' => '#/components/responses/Problem']]]];
        $window = [['name' => 'from', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']], ['name' => 'to', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']]];

        return response()->json([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Leezr API', 'version' => '1.0.0', 'description' => 'Machine identities only (service accounts). The company is deduced from the token. Opaque ids. No personal or sensitive field in v1. Writes go through the same business rules as the application; a leave created by the API is pending — the decision stays human.'],
            'servers' => [['url' => rtrim(config('app.url'), '/').'/api/v1']],
            'components' => [
                'securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'Scopes: '.implode(', ', array_keys(ApiScopes::CATALOG))]],
                'responses' => ['Problem' => ['description' => 'RFC 9457 problem details', 'content' => ['application/problem+json' => ['schema' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string'], 'title' => ['type' => 'string'], 'status' => ['type' => 'integer'], 'detail' => ['type' => 'string'], 'errors' => ['type' => 'array'], 'request_id' => ['type' => 'string']]]]]]],
                'parameters' => ['IdempotencyKey' => ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string', 'maxLength' => 100]]],
            ],
            'paths' => [
                '/employees' => $list('Employees (work identity only)', 'employees:read', [['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string']]]),
                '/employees/{id}' => ['get' => ['summary' => 'One employee (ETag = version)', 'security' => [['bearer' => ['employees:read']]], 'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], 'responses' => ['200' => ['description' => 'The employee'], '404' => ['$ref' => '#/components/responses/Problem']]]],
                '/organization' => ['get' => ['summary' => 'Departments and positions', 'security' => [['bearer' => ['organization:read']]], 'responses' => ['200' => ['description' => 'Organization']]]],
                '/schedules' => $list('Published shifts (drafts never leave Leezr)', 'schedules:read', $window),
                '/time' => $list('Completed punches (no position)', 'time:read', $window),
                '/absences' => $list('Absences (type and period, never the reason)', 'absences:read', $window) + ['post' => [
                    'summary' => 'Request an absence (status pending; decided by a human in Leezr)', 'security' => [['bearer' => ['absences:write']]],
                    'parameters' => [['$ref' => '#/components/parameters/IdempotencyKey']],
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['employee_id', 'type', 'start_date', 'end_date'], 'properties' => ['employee_id' => ['type' => 'string'], 'type' => ['type' => 'string', 'description' => 'absence type code'], 'start_date' => ['type' => 'string', 'format' => 'date'], 'end_date' => ['type' => 'string', 'format' => 'date']]]]]],
                    'responses' => ['201' => ['description' => 'Created (pending)'], '400' => ['$ref' => '#/components/responses/Problem'], '409' => ['$ref' => '#/components/responses/Problem'], '422' => ['$ref' => '#/components/responses/Problem']]]],
                '/events' => ['get' => ['summary' => 'Business events (light: type, resource, version), cursor = sequence', 'security' => [['bearer' => ['events:read']]], 'parameters' => [['name' => 'since', 'in' => 'query', 'schema' => ['type' => 'integer']], ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']]], 'responses' => ['200' => ['description' => 'Events (`data`, `next_since`, `has_more`)']]]],
            ],
            'webhooks' => ['event' => ['post' => ['summary' => 'Light notification signed with Leezr-Signature: t=…,v1=HMAC_SHA256(secret, t.body)', 'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'type' => ['type' => 'string'], 'occurred_at' => ['type' => 'string'], 'company' => ['type' => 'string'], 'data' => ['type' => 'object']]]]]], 'responses' => ['2XX' => ['description' => 'Acknowledged']]]]],
        ]);
    }
}
