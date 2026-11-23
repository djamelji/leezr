<?php

namespace App\Core\Fields;

use App\Core\Models\Company;
use App\Core\Modules\ModuleGate;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;

/**
 * ADR-867 (Workforce 6.0 phase 1) — single source of truth for HR data that the field catalogue also declares.
 *
 * Platform catalogue fields that duplicate data already owned by Workforce:
 *   job_title     → the employee's position (workforce_employees.job_role_id → JobRole.title)
 *   hire_date     → workforce_employees.hire_date
 *   contract_type → the current principal contract (EmploymentContract.contract_type)
 * When Workforce is active AND the person has an HR record in the company, these fields become READ-ONLY
 * projections of the canonical data (source 'canonical'): never stored a second time, never edited here, and
 * counted as filled when the canonical data exists. Without Workforce (or without an HR record), they remain
 * ordinary free fields with their single editor — compatibility unchanged.
 */
final class CanonicalFieldSource
{
    /** code => editor that owns the data (shown to the user as a link target). */
    public const CODES = [
        'job_title' => 'employment',
        'hire_date' => 'employment',
        'contract_type' => 'contract',
        'employee_status' => 'employment', // ADR-875 — the HR status is the employee lifecycle (hire, exit), never a free field
    ];

    /** employee lifecycle status → catalogue option of employee_status */
    private const STATUS_OPTIONS = ['active' => 'active', 'terminated' => 'inactive', 'inactive' => 'inactive', 'suspended' => 'suspended'];

    /** Catalogue select options for contract_type (FieldDefinitionCatalog) ← contract codes. */
    private const CONTRACT_LABELS = ['cdi' => 'CDI', 'cdd' => 'CDD', 'stage' => 'Stage', 'alternance' => 'Alternance', 'freelance' => 'Freelance', 'interim' => 'Interim'];

    public static function isCanonical(FieldDefinition $definition): bool
    {
        return $definition->company_id === null && array_key_exists($definition->code, self::CODES);
    }

    public static function enabledFor(Company $company): bool
    {
        return ModuleGate::isActive($company, 'workforce'); // no cross-request memo (workers reuse the request object)
    }

    /** @param  iterable<int>  $definitionIds */
    public static function anyCanonical(iterable $definitionIds): bool
    {
        $ids = collect($definitionIds)->all();

        return $ids !== [] && FieldDefinition::whereIn('id', $ids)->whereNull('company_id')->whereIn('code', array_keys(self::CODES))->exists();
    }

    public static function editorOf(string $code): ?string
    {
        return self::CODES[$code] ?? null;
    }

    /** Canonical value of one code for one employee (relations loaded lazily, batch callers preload them). */
    public static function value(string $code, Employee $employee): mixed
    {
        return match ($code) {
            'job_title' => $employee->jobRole?->title,
            'hire_date' => $employee->hire_date?->toDateString(),
            'contract_type' => self::contractLabel(self::currentContract($employee)?->contract_type),
            'employee_status' => self::STATUS_OPTIONS[$employee->status] ?? $employee->status,
            default => null,
        };
    }

    /**
     * Batch canonical values: [employee_id => [code => value]] in 2 queries, whatever the number of employees.
     *
     * @param  int[]  $employeeIds
     * @param  bool|null  $enabled  Workforce state already known by the caller (avoids re-running ModuleGate)
     */
    public static function batch(Company $company, array $employeeIds, ?bool $enabled = null): array
    {
        if ($employeeIds === [] || ! ($enabled ?? self::enabledFor($company))) {
            return [];
        }
        // ONE query whatever the number of employees (people list / completeness budgets, M7Lot4PerformanceTest).
        $rows = \Illuminate\Support\Facades\DB::table('workforce_employees as e')
            ->leftJoin('workforce_job_roles as r', 'r.id', '=', 'e.job_role_id')
            ->leftJoin('workforce_employment_contracts as c', function ($j) {
                $j->on('c.employee_id', '=', 'e.id')->where('c.is_current', true)->where('c.status', '!=', EmploymentContract::STATUS_CANCELLED);
            })
            ->where('e.company_id', $company->id)->whereIn('e.id', $employeeIds)
            ->get(['e.id', 'e.hire_date', 'e.status', 'r.title as job_title', 'c.contract_type']);
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->id] = [
                'job_title' => $r->job_title,
                'hire_date' => $r->hire_date ? substr((string) $r->hire_date, 0, 10) : null,
                'contract_type' => self::contractLabel($r->contract_type),
                'employee_status' => self::STATUS_OPTIONS[$r->status] ?? $r->status,
            ];
        }

        return $out;
    }

    private static function currentContract(Employee $employee): ?EmploymentContract
    {
        return EmploymentContract::withoutGlobalScopes()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->where('is_current', true)->whereNotIn('status', [EmploymentContract::STATUS_CANCELLED])->first(['id', 'contract_type']);
    }

    private static function contractLabel(?string $type): ?string
    {
        return $type === null ? null : (self::CONTRACT_LABELS[$type] ?? strtoupper($type));
    }
}
