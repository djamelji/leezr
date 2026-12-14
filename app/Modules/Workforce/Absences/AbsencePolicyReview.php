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
            'legal_basis' => $meta['legal_basis'] ?? null, 'acquisition' => $meta['acquisition'] ?? null, // ADR-959.6
            'entitlement' => self::entitlementState($t), // M-D.1
            'period_end' => self::periodEndState($t)]; // M-D.2
    }

    /** M-D.1 — a non-statutory monthly type (RTT, company policy) : its annual figure is the Company's (agreement) */
    public static function entitlementIsCompanys(LeaveType $t): bool
    {
        $basis = $t->metadata['legal_basis'] ?? null;
        if ($basis === null && $t->is_system) { // a type provisioned before ADR-959.6 : the reference list's basis for its code
            $basis = collect(\Database\Seeders\LeaveTypeSeeder::typesForMarket((string) ($t->market_key ?: 'FR')))->firstWhere('code', $t->code)['legal_basis'] ?? null;
        }

        return $t->accrual_mode === LeaveType::ACCRUAL_MONTHLY && $basis !== null && $basis !== 'statutory';
    }

    /**
     * M-D.1 — where the annual figure comes from :
     *  - `to_decide` : acquisition not opened, no figure decided (nothing acquired) ;
     *  - `decided`   : stated by the Company (who, when) — 0 included, a decision to acquire nothing ;
     *  - `to_review` : acquisition open on a figure nobody decided (the former « 12 days proposed » of the reference list,
     *                  before M-D.1) — balances untouched, shown to the Company to confirm or correct ; never changed silently.
     */
    public static function entitlementState(LeaveType $t): ?array
    {
        if (! self::entitlementIsCompanys($t)) {
            return null;
        }
        $acq = (array) (($t->metadata ?? [])['acquisition'] ?? []);
        $decided = $acq['entitlement'] ?? null;
        // acquiring (configured, or a historical type never marked) on a figure nobody decided = to review
        $status = $decided ? 'decided' : (($acq['status'] ?? null) === 'to_configure' ? 'to_decide' : 'to_review');

        return ['status' => $status, 'editable' => true, 'annual_hundredths' => $status === 'to_decide' ? null : (int) $t->annual_entitlement_hundredths,
            'decided_by' => $decided['by'] ?? null, 'decided_at' => $decided['at'] ?? null];
    }

    /** M-D.1 — the Company stated the figure (audited, before → after) ; applies from the next accrual, history untouched */
    public static function recordEntitlement(LeaveType $t, int $actorId, int $before): void
    {
        $meta = (array) ($t->metadata ?? []);
        $meta['acquisition'] = (array) ($meta['acquisition'] ?? []) + [];
        $meta['acquisition']['entitlement'] = ['hundredths' => (int) $t->annual_entitlement_hundredths, 'by' => $actorId, 'at' => now()->toIso8601String()];
        $t->forceFill(['metadata' => $meta])->save();
        app(\App\Core\Audit\AuditLogger::class)->logCompany(companyId: (int) $t->company_id, action: 'leave_type.entitlement_decided', targetType: 'leave_type', targetId: (string) $t->id,
            options: ['actorId' => $actorId, 'metadata' => ['category' => 'workforce.leave', 'code' => $t->code, 'before_hundredths' => $before, 'after_hundredths' => (int) $t->annual_entitlement_hundredths]]);
    }

    /**
     * M-D.2 — the end of the period of an agreement type (RTT…) : what is carried into the next calendar year (a cap, 0
     * included : nothing carried) and until which month — the Company's agreement, never Leezr's. `to_decide` : the type is
     * NEVER closed (no right lost without a stated policy) ; `to_review` : a cap configured before M-D.2 without a recorded
     * decision — shown, not applied.
     */
    public static function periodEndState(LeaveType $t): ?array
    {
        if (! self::entitlementIsCompanys($t)) {
            return null;
        }
        $decided = (($t->metadata ?? [])['period_end'] ?? null);
        if ($decided) {
            return ['status' => 'decided', 'carry_over_hundredths' => (int) $decided['carry_over_hundredths'], 'deadline_month' => $decided['deadline_month'] ?? null,
                'decided_by' => $decided['by'] ?? null, 'decided_at' => $decided['at'] ?? null];
        }

        return ['status' => (int) $t->carry_over_hundredths > 0 || $t->carry_over_deadline_month !== null ? 'to_review' : 'to_decide',
            'carry_over_hundredths' => null, 'deadline_month' => null, 'decided_by' => null, 'decided_at' => null];
    }

    /** M-D.2 — the Company states the end of the period (audited, before → after) ; applies to the next closing only */
    public static function recordPeriodEnd(LeaveType $t, int $actorId, int $carryHundredths, ?int $deadlineMonth): void
    {
        $before = self::periodEndState($t);
        $meta = (array) ($t->metadata ?? []);
        $meta['period_end'] = ['carry_over_hundredths' => $carryHundredths, 'deadline_month' => $deadlineMonth, 'by' => $actorId, 'at' => now()->toIso8601String()];
        $t->forceFill(['metadata' => $meta, 'carry_over_hundredths' => $carryHundredths, 'carry_over_deadline_month' => $deadlineMonth])->save();
        app(\App\Core\Audit\AuditLogger::class)->logCompany(companyId: (int) $t->company_id, action: 'leave_type.period_end_decided', targetType: 'leave_type', targetId: (string) $t->id,
            options: ['actorId' => $actorId, 'metadata' => ['category' => 'workforce.leave', 'code' => $t->code,
                'before' => ['status' => $before['status'] ?? null, 'carry_over_hundredths' => $before['carry_over_hundredths'] ?? null, 'deadline_month' => $before['deadline_month'] ?? null],
                'after' => ['carry_over_hundredths' => $carryHundredths, 'deadline_month' => $deadlineMonth]]]);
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
