<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Workforce\LeaveRequest;

/**
 * Lot 3 (ADR-907) — the ONE vocabulary of an absence, from facts already recorded (never a new judgement) :
 *  - `leave_request` / `leave` : a leave on a balance type, asked then approved ;
 *  - `reported` (signalée) : announced by the person, awaiting the manager ;
 *  - `confirmed` (constatée) : declared or qualified by an authorised person ;
 *  - `justified` : a supporting document is attached.
 * A presumed absence and an unjustified absence after decision are PRESENCE INCIDENTS (ADR-905), not leaves : a missing
 * punch is never turned into a definitive unjustified absence automatically.
 */
final class AbsenceState
{
    public static function of(LeaveRequest $l): string
    {
        if (in_array($l->justification_status ?? null, ['submitted', 'accepted'], true) || (($l->justification_status ?? null) === null && ! empty($l->metadata['justification'] ?? null))) {
            return 'justified';
        }
        $approved = in_array($l->status, [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED], true);
        if (($l->metadata['absence_state'] ?? null) === 'confirmed') {
            return 'confirmed'; // declared / qualified by an authorised person (WorkDayService)
        }
        $type = $l->leaveType && array_key_exists('accrual_mode', $l->leaveType->getAttributes()) ? $l->leaveType : \App\Core\Workforce\LeaveType::withoutGlobalScopes()->where('company_id', $l->company_id)->where('id', $l->leave_type_id)->first();
        if ($type?->consumesBalance()) {
            return $approved ? 'leave' : 'leave_request'; // a paid leave (balance) : asked, then approved
        }

        // announced by the person : « reported » until an authorised person confirms it (approval or declaration)
        return $approved ? 'confirmed' : 'reported';
    }
}
