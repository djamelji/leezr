<?php

namespace App\Core\Workforce;

use Carbon\CarbonImmutable;

/**
 * ADR-939 (ADR-937 P1-A) — the person's SITUATION in the company, DERIVED from dated facts already recorded (no new
 * state stored) : preparatory recruit, hire date, termination date, employee status. Distinct from the contract status,
 * the account status and the onboarding status.
 *
 *   arriving   recruit being prepared, or hire date still to come            → view « Arrivées »
 *   active     in post                                                        → view « En poste »
 *   absent     on leave / suspended : the relationship continues (never an exit) → view « En poste »
 *   departing  end date decided and not passed yet (the person still works until that day included) → view « Départs »
 *   former     end date passed : history kept, never deleted                  → view « Anciens collaborateurs »
 */
final class EmploymentSituation
{
    public const VIEWS = ['in_post', 'arrivals', 'departures', 'former'];

    private const VIEW_OF = ['arriving' => 'arrivals', 'active' => 'in_post', 'absent' => 'in_post', 'departing' => 'departures', 'former' => 'former'];

    /** @return array{situation: string, view: string, date: ?string} */
    public static function of(Employee $e, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::today())->toDateString();
        $end = $e->termination_date?->toDateString();
        // ADR-942 (L1237-13) : a mutual termination without a confirmed approval is not final on its date alone
        $dep = (array) ($e->metadata['departure'] ?? []);
        if ($end !== null && $end < $today && $e->status !== Employee::STATUS_TERMINATED && self::awaitsFormalities($dep)) {
            return ['situation' => 'departing', 'view' => self::VIEW_OF['departing'], 'date' => $end, 'held' => 'homologation'];
        }
        $hire = $e->hire_date?->toDateString();
        [$situation, $date] = match (true) {
            $e->isPreparatory() => ['arriving', $hire],
            $e->status === Employee::STATUS_TERMINATED => $end !== null && $end >= $today ? ['departing', $end] : ['former', $end],
            $end !== null && $end >= $today => ['departing', $end],
            $end !== null => ['former', $end], // ADR-940 : the end date has passed — former even before the daily application
            $hire !== null && $hire > $today => ['arriving', $hire],
            $e->status === Employee::STATUS_INACTIVE => ['arriving', $hire],
            in_array($e->status, [Employee::STATUS_ON_LEAVE, Employee::STATUS_SUSPENDED], true) => ['absent', null],
            default => ['active', null],
        };

        $out = ['situation' => $situation, 'view' => self::VIEW_OF[$situation], 'date' => $date];
        // ADR-959 — contract active ≠ hiring finalised ≠ payroll ready : an arriving person whose contract has already started
        // is said as such (the payroll already expects them) ; nothing is finalised automatically
        if ($situation === 'arriving' && $e->id) {
            $started = EmploymentContract::withoutGlobalScopes()->where('company_id', $e->company_id)->where('employee_id', $e->id)
                ->where('status', EmploymentContract::STATUS_ACTIVE)->whereDate('start_date', '<=', $today)->min('start_date');
            if ($started) {
                $out['contract_active_since'] = \Illuminate\Support\Carbon::parse($started)->toDateString();
            }
        }

        return $out;
    }

    public static function awaitsFormalities(array $departure): bool
    {
        return ($departure['end_kind'] ?? null) === 'conventional_break' && empty($departure['details']['homologation_at']);
    }

    /** People counted in the workforce today : in post (present or absent) and departing (until their last day). */
    public static function countsInWorkforce(string $situation): bool
    {
        return in_array($situation, ['active', 'absent', 'departing'], true);
    }
}
