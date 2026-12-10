<?php

namespace App\Modules\Workforce\Absences;

/**
 * ADR-962.70 — the canonical NATURES of absence, the one definition every Workforce consumer reads (validation, policy,
 * stoppage file, proposals, convention copies). A category says what an absence IS ; what a Market makes of it
 * (floors, acquisition suspended / reduced / assimilated) stays Market data keyed by these values, never coded here.
 * Owner's decision (2026-12-10) : maternity, paternity and adoption are three natures (no longer « family events »),
 * occupational disease is its own nature (a work stoppage, like an accident at work).
 */
enum AbsenceCategory: string
{
    case PaidLeave = 'paid_leave';
    case Sickness = 'sickness';
    case OccupationalDisease = 'occupational_disease';
    case WorkAccident = 'work_accident';
    case CommuteAccident = 'commute_accident';
    case Maternity = 'maternity';
    case Paternity = 'paternity';
    case Adoption = 'adoption';
    case FamilyEvent = 'family_event';
    case Authorized = 'authorized';
    case Personal = 'personal';
    case Unauthorized = 'unauthorized';
    case MedicalAppointment = 'medical_appointment';
    case Training = 'training';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }

    /** the natures whose file carries a « work stoppage / AT-MP » administrative section */
    public function isStoppage(): bool
    {
        return in_array($this, [self::Sickness, self::OccupationalDisease, self::WorkAccident, self::CommuteAccident], true);
    }

    /** @return list<string> */
    public static function stoppageValues(): array
    {
        return array_values(array_map(fn (self $c) => $c->value, array_filter(self::cases(), fn (self $c) => $c->isStoppage())));
    }

    public static function isStoppageValue(?string $value): bool
    {
        return $value !== null && (self::tryFrom($value)?->isStoppage() ?? false);
    }
}
