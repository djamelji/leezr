<?php

namespace App\Modules\Integrations\Api;

/**
 * ADR-871 — scope catalogue of the public API v1 (`resource:action`, read and write always distinct, no generic
 * scope). Each scope needs: a company permission that the CREATOR of the service account must still hold (re-checked
 * at each call — if the admin loses it, the scope falls), an active module, and a sensitivity class. Sensitive scopes
 * require a written reason at creation and every read is audit-logged.
 * Only scopes with a real endpoint are listed (no promise without implementation).
 */
final class ApiScopes
{
    public const CATALOG = [
        'employees:read' => ['permission' => 'workforce.view', 'module' => 'workforce', 'sensitivity' => 'work'],
        'organization:read' => ['permission' => 'workforce.view', 'module' => 'workforce', 'sensitivity' => 'work'],
        'schedules:read' => ['permission' => 'workforce.planning_view', 'module' => 'workforce_planning', 'sensitivity' => 'work'],
        'time:read' => ['permission' => 'workforce.timesheet_approve', 'module' => 'workforce', 'sensitivity' => 'work'],
        'absences:read' => ['permission' => 'workforce.leave_view_all', 'module' => 'workforce_leave', 'sensitivity' => 'work'],
        'absences:write' => ['permission' => 'workforce.leave_manage', 'module' => 'workforce_leave', 'sensitivity' => 'work'],
        'events:read' => ['permission' => 'workforce.view', 'module' => 'workforce', 'sensitivity' => 'work'],
        'expenses:read' => ['permission' => 'workforce.expenses_approve', 'module' => 'workforce', 'sensitivity' => 'work'], // ADR-873
        // ADR-872 — MCP server for an external assistant: read tools / draft tools only (never level 3).
        'assistant:read' => ['permission' => 'workforce.view', 'module' => 'workforce', 'sensitivity' => 'work'],
        'assistant:draft' => ['permission' => 'workforce.view', 'module' => 'workforce', 'sensitivity' => 'work'],
    ];

    public static function exists(string $scope): bool
    {
        return isset(self::CATALOG[$scope]);
    }

    public static function sensitive(string $scope): bool
    {
        return in_array(self::CATALOG[$scope]['sensitivity'] ?? 'sensitive', ['sensitive', 'contractual', 'personal'], true);
    }
}
