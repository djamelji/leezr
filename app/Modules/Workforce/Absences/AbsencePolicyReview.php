<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Workforce\LeaveType;

/**
 * ADR-910 R3 (GA-10) — the policy of every absence type has a STATE the Company sees and decides :
 *  - `absent`    : no policy recorded (types created before the absence policies) — the effective default applies,
 *                  which is « other, no document » : said, never presented as a decision ;
 *  - `proposed`  : a PROPOSAL computed from the type's nature (its code) — category, unit, durations ; it never
 *                  invents an obligation : the document stays « to decide » unless a validated Market floor imposes it ;
 *  - `confirmed` : the Company decided (in the type drawer : author and date kept, audited) ;
 *  - `imposed`   : a validated Market floor binds the category's document policy (shown with its origin).
 * Nothing is ever written without the Company's confirmation : the historical types are never changed silently.
 */
final class AbsencePolicyReview
{
    /** nature → proposal (no document obligation, no delay : those are decisions or validated Market data) */
    private const PROPOSALS = [
        'annual_leave' => ['category' => 'paid_leave', 'counting_unit' => 'days', 'durations' => ['full', 'multi']],
        'rtt' => ['category' => 'authorized', 'counting_unit' => 'days', 'durations' => ['full', 'multi']],
        'sick_leave' => ['category' => 'sickness', 'counting_unit' => 'days', 'durations' => ['full', 'multi'], 'extendable' => true],
        'maternity' => ['category' => 'maternity', 'counting_unit' => 'days', 'durations' => ['multi']], // ADR-962.70 : its own nature
        'paternity' => ['category' => 'paternity', 'counting_unit' => 'days', 'durations' => ['full', 'multi']],
        'unpaid' => ['category' => 'personal', 'counting_unit' => 'days', 'durations' => ['full', 'multi']],
    ];

    /** ADR-962.71 — the nature proposed for a reference code (null when none is known) */
    public static function proposedCategory(string $code): ?string
    {
        return self::PROPOSALS[$code]['category'] ?? null;
    }

    public static function state(LeaveType $t): array
    {
        $meta = (array) ($t->metadata ?? []);
        $policy = app(AbsenceFileService::class)->policy($t);
        $imposed = $policy['justification_floor'] !== null;
        // ADR-962.69 (C3) — CONFIRMED only by a recorded decision (an explicit save by an administrator, audited) ; a type
        // carrying a category without one (convention copy conv_*, historical configuration of unknown provenance) is
        // PROPOSED, its own values as the proposal. No effect on rights : confirmation only opens a non-statutory acquisition.
        $own = $t->category !== null ? array_filter(['category' => $t->category, 'counting_unit' => $t->counting_unit, 'durations' => $t->durations,
            'extendable' => $t->extendable ?: null], fn ($v) => $v !== null) : null;
        if (($meta['policy']['status'] ?? null) === 'confirmed') {
            $state = $imposed ? 'imposed' : 'confirmed';
        } else {
            $state = isset(self::PROPOSALS[$t->code]) || $own ? 'proposed' : 'absent';
        }
        $base = self::PROPOSALS[$t->code] ?? $own;

        return ['state' => $state, 'confirmed_by' => $meta['policy']['confirmed_by'] ?? null, 'confirmed_at' => $meta['policy']['confirmed_at'] ?? null,
            // ADR-962.68 (P2) — an ordinary paid leave needs no supporting document : proposed « none » (or the Market floor
            // when a validated one exists) ; the other natures stay a decision
            'proposal' => $state === 'proposed' ? $base + ['justification_policy' => ($base['category'] ?? null) === 'paid_leave' ? ($policy['justification_floor'] ?? 'none') : ($t->justification_policy ?? null)] : null,
            'floor' => $policy['justification_floor'], 'floor_review' => $policy['floor_review'],
            'legal_basis' => $meta['legal_basis'] ?? null, 'acquisition' => $meta['acquisition'] ?? null]; // ADR-959.6
    }

    /** The Company confirmed the policy in the drawer : who, when (audited) ; the fields themselves are saved by the caller. */
    public static function confirm(LeaveType $t, int $actorId, ?string $acquisitionFrom = null): void
    {
        $meta = (array) ($t->metadata ?? []);
        $meta['policy'] = ['status' => 'confirmed', 'confirmed_by' => $actorId, 'confirmed_at' => now()->toIso8601String()];
        // ADR-959.6 — configuring a non-statutory type opens its acquisition from the month the Company states
        if (($meta['acquisition']['status'] ?? null) === 'to_configure') {
            // ADR-959.7 — confirmed_at ≠ effective_from : the right may apply before Leezr was configured (never after today)
            $from = $acquisitionFrom && $acquisitionFrom <= now()->format('Y-m') ? $acquisitionFrom : now()->format('Y-m');
            $meta['acquisition'] = ['status' => 'configured', 'from' => $from, 'by' => $actorId, 'confirmed_at' => now()->toIso8601String()];
        }
        $t->forceFill(['metadata' => $meta])->save();
        app(\App\Core\Audit\AuditLogger::class)->logCompany(companyId: (int) $t->company_id, action: 'leave_type.policy_confirmed', targetType: 'leave_type', targetId: (string) $t->id,
            options: ['actorId' => $actorId, 'metadata' => ['category' => 'workforce.leave', 'policy' => array_intersect_key($t->toArray(), array_flip(['category', 'durations', 'counting_unit', 'justification_policy', 'justification_delay_hours', 'extendable', 'declarable_by', 'validated_by', 'payroll_effect']))]]);
    }
}
