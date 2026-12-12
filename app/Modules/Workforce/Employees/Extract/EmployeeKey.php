<?php

namespace App\Modules\Workforce\Employees\Extract;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P1c-3 bis (ADR-966.27) — the ONE key an archive gives a person employed : the employee number, or « #<technical id> »
 * when the company never gave one (the number is optional). Every file of the archive refers to an employee with this
 * key, workforce/employees.csv included, so a row is never left unattributed (an empty cell would mean « nobody »).
 *
 * P1c-4 (ADR-966.30) — injective : the number is unique per company (we_employee_number_unique), and a real number that
 * itself starts with « # » is escaped by one more « # » (« #12 » → « ##12 »), so it can never equal the key « #12 » of the
 * employee 12 without number (a key without number is « # » followed by digits only). The key is the number visible at the
 * extraction date ; across archives (a number may change) the stable link is employees.csv « employee_id » (technical id).
 */
final class EmployeeKey
{
    public const WITHOUT_NUMBER = '#';

    public static function of(?string $number, int|string $id): string
    {
        if ($number === null || trim($number) === '') {
            return self::WITHOUT_NUMBER.$id;
        }

        return str_starts_with($number, self::WITHOUT_NUMBER) ? self::WITHOUT_NUMBER.$number : $number;
    }

    /** @return Collection<int, string> employee id => key, for one company */
    public static function map(int $companyId): Collection
    {
        return DB::table('workforce_employees')->where('company_id', $companyId)->get(['id', 'employee_number'])
            ->mapWithKeys(fn ($e) => [$e->id => self::of($e->employee_number, $e->id)]);
    }
}
