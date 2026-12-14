<?php

namespace App\Modules\Platform\Audit;

use App\Core\Audit\CompanyAuditLog;

/**
 * M-C.1 (2026-12-14) — what Platform may read of a COMPANY's audit log. An explicit, restrictive projection:
 *
 * - every row keeps who / what / when / on what (action, actor, target, severity, date, correlation) : enough to
 *   follow a company's activity ;
 * - its DETAILS (diff_before, diff_after, metadata) are shown only for the administrative events listed in VISIBLE,
 *   and only the keys listed for that event. Any other event — HR events (absences, contracts, people, payroll…),
 *   free texts, and every event added later without a decision — keeps its details for the company only : withheld
 *   by default (« details_withheld »), never partially guessed ;
 * - the requester's network trace (ip_address, user_agent) of a company member is never shown to Platform.
 *
 * Applied when reading (the source log is never modified) : rows recorded before this projection are covered too.
 * The company's own audit views (company permissions) are untouched.
 */
final class PlatformCompanyAuditProjection
{
    /** event → detail keys Platform may read (top level of diff_before, diff_after and metadata) */
    public const VISIBLE = [
        'company.suspended' => ['status', 'suspension_reason'],
        'company.reactivated' => ['status'],
        'company.settings_updated' => ['name'],
        'company.versioned_initialized' => ['modules', 'presets', 'jobdomain'],
        'module.enabled' => ['module_key'],
        'module.disabled' => ['module_key'],
        'module.lifecycle_scheduled' => ['module_key', 'action', 'effective_at'],
        'module.lifecycle_cancelled' => ['module_key'],
        'module.lifecycle_executed' => ['intent_id', 'action'],
        'module.lifecycle_failed' => ['intent_id', 'action'],
        'module.access_configured' => ['roles'],
        'role.permission_revoked' => ['source', 'permission'],
        'role.capabilities_changed' => ['source', 'changes'],
        'role.created' => ['key', 'name'],
        'role.updated' => ['key', 'name'],
        'role.deleted' => ['key', 'name'],
        'jobdomain.company_field_updated' => ['jobdomain', 'field'],
        'jobdomain.company_field_reset' => ['jobdomain', 'field'],
        'subscription.plan_change_requested' => ['plan_key', 'interval'],
        'subscription.plan_change_executed' => ['plan_key', 'interval', 'trial_ends_at', 'action', 'days'],
        'subscription.plan_change_cancelled' => ['plan_key', 'interval'],
        'billing.refund' => ['refund_id', 'payment_id', 'amount', 'destination', 'origin'],
        'company_export.requested' => ['result', 'origin'],
        'company_export.ready' => ['result'],
        'company_export.failed' => ['result', 'reason', 'attempt', 'recoveries', 'recovery', 'of', 'temporary', 'delay_seconds'],
        'company_export.downloaded' => ['origin', 'result', 'status', 'size_bytes', 'by_recipient'],
        'company_export.revoked' => ['result', 'by'],
        'company_export.exceptional_requested' => ['result', 'origin'],
        'company_export.exceptional_approved' => ['result'],
        'company_export.exceptional_rejected' => ['result'],
        'company_export.exceptional_blocked' => ['result'],
    ];

    /** @return array<string, mixed> */
    public static function row(CompanyAuditLog $log): array
    {
        $raw = $log->getAttributes();
        $hasDetails = ($raw['diff_before'] ?? null) !== null || ($raw['diff_after'] ?? null) !== null || ($raw['metadata'] ?? null) !== null;
        $keys = self::VISIBLE[$log->action] ?? null;

        return [
            'id' => $log->id,
            'company_id' => $log->company_id,
            'actor_id' => $log->actor_id,
            'actor_type' => $log->actor_type,
            'action' => $log->action,
            'target_type' => $log->target_type,
            'target_id' => $log->target_id,
            'severity' => $log->severity,
            'correlation_id' => $log->correlation_id,
            'created_at' => $log->created_at,
            'diff_before' => $keys === null ? null : self::only($log->diff_before, $keys),
            'diff_after' => $keys === null ? null : self::only($log->diff_after, $keys),
            'metadata' => $keys === null ? null : self::only($log->metadata, $keys),
            'details_withheld' => $hasDetails && $keys === null,
        ];
    }

    /** @param  list<string>  $keys */
    private static function only(mixed $values, array $keys): ?array
    {
        if (! is_array($values)) {
            return null;
        }
        $kept = array_intersect_key($values, array_flip($keys));

        return $kept === [] ? null : $kept;
    }
}
