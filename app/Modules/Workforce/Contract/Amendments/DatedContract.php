<?php

namespace App\Modules\Workforce\Contract\Amendments;

use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;

/**
 * C2 (ADR-907) — the contract AS IT STANDS at a date (ContractSituation, signed amendments whose date is reached
 * included), as an unsaved EmploymentContract the existing engines can read. Falls back to the current contract when
 * no contract covers the date (unchanged behaviour). Never saved.
 */
final class DatedContract
{
    public static function at(Employee $employee, string|\DateTimeInterface $date): ?EmploymentContract
    {
        $s = ContractSituation::at($employee, $date, includeSigned: true);
        if ($s === null) {
            return $employee->currentContract;
        }
        $v = $s['values'];
        $c = $s['contract']->replicate();
        $c->id = $s['contract']->id;
        $c->exists = true;
        foreach (['work_model_key', 'weekly_hours', 'end_date', 'convention_collective_id', 'time_basis', 'forfait_days', 'forfait_reference_start', 'forfait_hours_volume', 'forfait_hours_period', 'professional_category', 'classification_coefficient', 'establishment_id', 'category_ref_id'] as $k) {
            $c->{$k} = $v[$k];
        }
        // C2.1 : a convention set by an amendment is justified by that amendment's reason
        $ccOrigin = $s['origins']['convention_collective_id'] ?? '';
        $c->convention_exception_reason = str_starts_with($ccOrigin, 'amendment:')
            ? \App\Core\Workforce\EmploymentContractAmendment::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('id', (int) substr($ccOrigin, 10))->value('reason')
            : $s['contract']->convention_exception_reason;
        $c->metadata = array_merge($s['contract']->metadata ?? [], ['work_location_id' => $v['work_location_id'], 'classification' => $v['classification']]);

        return $c;
    }

    /** The regime terms that differ between two dates (a change inside a period : signalled, never prorated — C4 / D06). */
    public static function regimeChanges(Employee $employee, string $from, string $to): array
    {
        $a = ContractSituation::at($employee, $from, includeSigned: true)['values'] ?? null;
        $b = ContractSituation::at($employee, $to, includeSigned: true)['values'] ?? null;
        if ($a === null || $b === null) {
            return [];
        }
        $out = [];
        foreach (['work_model_key', 'weekly_hours', 'time_basis', 'forfait_days'] as $k) {
            if ((string) ($a[$k] ?? '') !== (string) ($b[$k] ?? '')) {
                $out[$k] = ['from' => $a[$k], 'to' => $b[$k]];
            }
        }

        return $out;
    }
}
