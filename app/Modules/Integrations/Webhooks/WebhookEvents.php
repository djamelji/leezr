<?php

namespace App\Modules\Integrations\Webhooks;

/**
 * ADR-871 — business events a Company can subscribe to (light payload: id, type, resource, version — never personal
 * data; the receiver reads the resource back through the API with its own scopes). Each event family is visible only
 * to subscriptions whose creator holds the matching right (same catalogue as the API scopes).
 */
final class WebhookEvents
{
    /** Only types the bus really emits (WorkforceLive) — a subscription can never wait for an event that does not exist. */
    public const CATALOG = [
        'leave.requested' => 'absences:read', 'leave.approved' => 'absences:read', 'leave.rejected' => 'absences:read', 'leave.cancelled' => 'absences:read', 'leave.consumed' => 'absences:read',
        'shift.created' => 'schedules:read', 'shift.updated' => 'schedules:read', // published shifts only (drafts never leave Leezr; I9: a published shift is never deleted)
        'employee.updated' => 'employees:read',
        'time.clocked_in' => 'time:read', 'time.clocked_out' => 'time:read', 'time.day_approved' => 'time:read',
    ];

    public static function matches(array $subscribed, string $type): bool
    {
        return in_array($type, $subscribed, true);
    }
}
