<?php

use App\Modules\Integrations\Api\Http\V1\OpenApiController;
use App\Modules\Integrations\Api\Http\V1\V1Controller;
use Illuminate\Support\Facades\Route;

/*
| ADR-871 — public API v1 (machine identities only: no cookie, no session, no X-Company-Id).
| Mounted under /api/v1 with its own stack: api.v1 (identity, tenant, scope, rate, log) then api.idempotency on every POST.
*/

Route::get('/openapi.json', OpenApiController::class);

Route::group([], function () {
    Route::get('/employees', [V1Controller::class, 'employees'])->middleware('api.v1:employees:read');
    Route::get('/employees/{id}', [V1Controller::class, 'showEmployee'])->middleware('api.v1:employees:read');
    Route::get('/organization', [V1Controller::class, 'organization'])->middleware('api.v1:organization:read');
    Route::get('/schedules', [V1Controller::class, 'schedules'])->middleware('api.v1:schedules:read');
    Route::get('/time', [V1Controller::class, 'time'])->middleware('api.v1:time:read');
    Route::get('/absences', [V1Controller::class, 'absences'])->middleware('api.v1:absences:read');
    Route::post('/absences', [V1Controller::class, 'createAbsence'])->middleware(['api.v1:absences:write', 'api.idempotency']); // identity first, then idempotency
    Route::get('/events', [V1Controller::class, 'events'])->middleware('api.v1:events:read');
    // ADR-872 — MCP (JSON-RPC 2.0) for an external assistant, read / draft only
    Route::post('/mcp', \App\Modules\Core\Assistant\McpController::class)->middleware('api.v1:assistant:read');
});
