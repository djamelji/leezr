<?php

namespace App\Modules\Workforce\Departures;

use App\Core\Alerts\PlatformAlert;
use App\Core\Audit\AuditLogger;
use App\Core\Models\Membership;
use App\Platform\Models\PlatformUser;
use App\Core\Workforce\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-940.1 — a blocked owner hand-over is a PRIORITY Platform incident (Alert Center, critical), resolved only by this
 * procedure : the operator names an eligible member (active, not suspended, not departed) and a reason ; the transfer
 * re-checks everything under lock, is audited on both sides, and closes the incident. Nothing is chosen automatically ;
 * the generic « resolve / dismiss » of the alert is refused for this type.
 */
final class OwnerHandover
{
    public const TYPE = 'owner_transfer_blocked';

    public static function raiseIncident(Employee $e, Membership $owner, int $requestedSuccessor): PlatformAlert
    {
        $fp = PlatformAlert::fingerprint('workforce', self::TYPE, 'membership', $owner->id);

        return PlatformAlert::updateOrCreate(['fingerprint' => $fp], [
            'source' => 'workforce', 'type' => self::TYPE, 'severity' => 'critical', 'status' => 'active', 'company_id' => $e->company_id,
            'title' => 'Owner hand-over blocked after a departure',
            'description' => 'The departing owner left ; the chosen successor is no longer eligible. The former owner has no operational access. Name an eligible member to take over ownership.',
            'target_type' => 'membership', 'target_id' => $owner->id, 'resolved_at' => null,
            'metadata' => ['employee_id' => $e->id, 'former_owner_user_id' => $owner->user_id, 'requested_successor_user_id' => $requestedSuccessor, 'termination_date' => $e->termination_date?->toDateString()],
        ]);
    }

    /** @return list<array{user_id: int, name: string, email: ?string, role: string}> eligible members, never the former owner */
    public static function candidates(PlatformAlert $alert): array
    {
        $owner = self::owner($alert);
        if (! $owner) {
            return [];
        }

        return Membership::query()->where('company_id', $alert->company_id)->where('user_id', '!=', $owner->user_id)->with('user:id,first_name,last_name,email')->get()
            ->filter(fn (Membership $m) => DepartureService::validSuccessor($owner, $m))
            ->map(fn (Membership $m) => ['user_id' => $m->user_id, 'name' => trim(($m->user?->first_name ?? '').' '.($m->user?->last_name ?? '')) ?: (string) $m->user?->email,
                'email' => $m->user?->email, 'role' => $m->role])->values()->all();
    }

    public static function resolve(PlatformAlert $alert, int $successorUserId, string $reason, ?PlatformUser $operator): PlatformAlert
    {
        if ($alert->type !== self::TYPE || ! in_array($alert->status, ['active', 'acknowledged'], true)) {
            throw ValidationException::withMessages(['alert' => ['This incident is not an open owner hand-over.']]);
        }
        if (mb_strlen(trim($reason)) < 10) {
            throw ValidationException::withMessages(['reason' => ['Explain the decision (at least 10 characters).']]);
        }

        return DB::transaction(function () use ($alert, $successorUserId, $reason, $operator) {
            $owner = Membership::query()->where('company_id', $alert->company_id)->where('user_id', (int) ($alert->metadata['former_owner_user_id'] ?? 0))->lockForUpdate()->first();
            $successor = Membership::query()->where('company_id', $alert->company_id)->where('user_id', $successorUserId)->lockForUpdate()->first();
            if (! $owner || ! $owner->isOwner()) {
                throw ValidationException::withMessages(['alert' => ['Ownership already changed : close this incident after checking the company.']]);
            }
            if (! DepartureService::validSuccessor($owner, $successor)) {
                throw ValidationException::withMessages(['successor_user_id' => ['This member is not eligible (active, not suspended, not departed, other than the former owner).']]);
            }
            $meta = ['employee_id' => $alert->metadata['employee_id'] ?? null, 'reason' => 'departure_platform_resolution', 'platform_reason' => $reason, 'alert_id' => $alert->id, 'platform_user_id' => $operator?->id];
            DepartureService::handOver($owner, $successor, $meta, 'platform');
            $e = Employee::withoutGlobalScopes()->where('company_id', $alert->company_id)->find($alert->metadata['employee_id'] ?? 0);
            if ($e) {
                $dep = (array) ($e->metadata['departure'] ?? []);
                $dep['owner_transfer'] = 'transferred_by_platform';
                $dep['access_result'] = app(DepartureService::class)->closeAccess($e->fresh());
                $e->metadata = array_merge((array) $e->metadata, ['departure' => $dep]);
                $e->save();
            }
            app(AuditLogger::class)->logPlatform('company.owner_handover_resolved', 'company', (string) $alert->company_id,
                ['metadata' => $meta + ['to_user_id' => $successorUserId], 'severity' => 'critical']);
            $alert->forceFill(['metadata' => array_merge((array) $alert->metadata, ['resolution' => ['to_user_id' => $successorUserId, 'reason' => $reason, 'by' => $operator?->id, 'at' => now()->toIso8601String()]])])->save();
            $alert->resolve();

            return $alert->fresh();
        });
    }

    private static function owner(PlatformAlert $alert): ?Membership
    {
        return Membership::query()->where('company_id', $alert->company_id)->where('user_id', (int) ($alert->metadata['former_owner_user_id'] ?? 0))->first();
    }
}
