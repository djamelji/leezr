<?php

namespace App\Modules\Workforce\Employees\Extract;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P1c-3 bis (ADR-966.27) — the ONE key an archive gives a person employed : the employee number, or « #<technical id> »
 * when the company never gave one (the number is optional). Every file of the archive refers to an employee with this
 * key, workforce/employees.csv included, so a row is never left unattributed (an empty cell would mean « nobody »).
 */
final class EmployeeKey
{
    public const WITHOUT_NUMBER = '#';

    public static function of(?string $number, int|string $id): string
    {
        return $number !== null && trim($number) !== '' ? $number : self::WITHOUT_NUMBER.$id;
    }

    /** @return Collection<int, string> employee id => key, for one company */
    public static function map(int $companyId): Collection
    {
        return DB::table('workforce_employees')->where('company_id', $companyId)->get(['id', 'employee_number'])
            ->mapWithKeys(fn ($e) => [$e->id => self::of($e->employee_number, $e->id)]);
    }
}
