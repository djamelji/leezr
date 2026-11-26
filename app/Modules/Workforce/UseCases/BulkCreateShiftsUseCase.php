<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Employee;
use App\Core\Workforce\EmploymentContract;
use App\Core\Workforce\LeaveRequest;
use App\Core\Workforce\ScheduleTemplate;
use App\Core\Workforce\Shift;
use App\Core\Workforce\WorkLocation;
use App\Modules\Workforce\Services\ShiftRuleValidator;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BulkCreateShiftsUseCase
{
    private const DEFAULT_BULK_LIMIT = 500;

    /**
     * Create multiple shifts from a template for multiple employees over a date range.
     *
     * @param  array<int>  $employeeIds
     */
    public function execute(
        int $companyId,
        int $scheduleTemplateId,
        array $employeeIds,
        string $dateFrom,
        string $dateTo,
        ?int $workLocationId = null,
        int $bulkLimit = self::DEFAULT_BULK_LIMIT,
    ): Collection {
        $template = ScheduleTemplate::withoutGlobalScopes()
            ->where('id', $scheduleTemplateId)
            ->where('company_id', $companyId)
            ->first();

        if (! $template) {
            throw new \DomainException(__('workforce_errors.schedule_template_not_found_or_does_not'));
        }

        if ($workLocationId) {
            $locationExists = WorkLocation::withoutGlobalScopes()
                ->where('id', $workLocationId)
                ->where('company_id', $companyId)
                ->exists();

            if (! $locationExists) {
                throw new \DomainException(__('workforce_errors.work_location_does_not_belong_to_this'));
            }
        }

        // CU — zone of the place : location → company's Market (was : `companies.timezone`, a column that does not exist,
        // so a bulk creation without location fell back to the application zone, UTC — one hour off in Paris in winter)
        $timezone = \App\Core\Workforce\ShiftTime::placeZone($companyId, $workLocationId);

        $dates = CarbonPeriod::create($dateFrom, $dateTo)->toArray();
        $totalShifts = count($employeeIds) * count($dates);

        // CORR #7: Bulk limit controlled by entitlement
        if ($totalShifts > $bulkLimit) {
            throw new \DomainException(__('workforce_errors.bulk_create_limit_exceeded_shifts_requested_maximum', ['p1' => $totalShifts, 'p2' => $bulkLimit]));
        }

        $templateSnapshot = $template->toSnapshot();

        return DB::transaction(function () use (
            $companyId, $employeeIds, $dates, $template, $templateSnapshot,
            $workLocationId, $timezone
        ) {
            $created = collect();

            foreach ($employeeIds as $employeeId) {
                // I3 + I4: Employee active + contract active
                $employee = Employee::withoutGlobalScopes()
                    ->where('id', $employeeId)
                    ->where('company_id', $companyId)
                    ->first();

                if (! $employee || $employee->status !== Employee::STATUS_ACTIVE) {
                    throw new \DomainException(__('workforce_errors.employee_is_not_active', ['p1' => $employeeId]));
                }

                $contract = $employee->currentContract;
                if (! $contract || $contract->status !== EmploymentContract::STATUS_ACTIVE) {
                    throw new \DomainException(__('workforce_errors.employee_has_no_active_contract', ['p1' => $employeeId]));
                }

                foreach ($dates as $dateCarbon) {
                    $dateString = $dateCarbon->toDateString();

                    // ADR-893 — a shift is WALL-CLOCK time of its zone (`timezone` column) : the template's hours are stored as
                    // they are. CU — was : converted to UTC instants and stored as wall clock ; hidden while the stored zone
                    // was UTC (missing `companies.timezone`), one hour off as soon as the zone is the real one.
                    $startAt = Carbon::parse("{$dateString} {$template->start_time}");
                    $endAt = Carbon::parse("{$dateString} {$template->end_time}");

                    // Handle overnight shifts (end_time < start_time means next day)
                    if ($endAt->lte($startAt)) {
                        $endAt->addDay();
                    }

                    // I1: Leave check
                    $hasLeave = LeaveRequest::withoutGlobalScopes()
                        ->where('company_id', $companyId)
                        ->where('employee_id', $employeeId)
                        ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_CONSUMED])
                        ->where('date_from', '<=', $dateString)
                        ->where('date_to', '>=', $dateString)
                        ->exists();

                    if ($hasLeave) {
                        throw new \DomainException(__('workforce_errors.employee_has_approved_leave_on', ['p1' => $employeeId, 'p2' => $dateString]));
                    }

                    // I2: Double booking
                    $hasOverlap = Shift::withoutGlobalScopes()
                        ->where('company_id', $companyId)
                        ->where('employee_id', $employeeId)
                        ->overlapping($startAt, $endAt)
                        ->exists();

                    if ($hasOverlap) {
                        throw new \DomainException(__('workforce_errors.employee_already_has_a_shift_overlapping_on', ['p1' => $employeeId, 'p2' => $dateString]));
                    }

                    // LOT F: effective work-time rules (daily rest, daily/weekly max, night work).
                    $breakMinutes = (int) ($templateSnapshot['break_duration_minutes'] ?? 0);
                    $ruleCheck = app(ShiftRuleValidator::class)->validate(
                        companyId: $companyId,
                        employeeId: $employeeId,
                        contract: $contract,
                        startAt: $startAt,
                        endAt: $endAt,
                        date: $dateString,
                        breakMinutes: $breakMinutes,
                    );

                    $shift = Shift::create([
                        'company_id' => $companyId,
                        'employee_id' => $employeeId,
                        'schedule_template_id' => $template->id,
                        'work_location_id' => $workLocationId,
                        'template_snapshot' => $templateSnapshot,
                        'date' => $dateString,
                        'start_at' => $startAt,
                        'end_at' => $endAt,
                        'timezone' => $timezone,
                        'status' => Shift::STATUS_DRAFT,
                        'metadata' => array_filter(['night_work' => $ruleCheck['night_work'], 'rule_warnings' => $ruleCheck['warnings'] ?: null], fn ($v) => $v !== null),
                    ]);

                    // M1.b (ADR-724) — ce chemin applique TOUJOURS un modèle : matérialise ses activités
                    // préconfigurées (via le service unique, validées, atomiques dans cette transaction).
                    // Pas de double-matérialisation : aucune copie ici (snapshot direct du modèle).
                    app(\App\Modules\Workforce\Services\CompositionMaterializer::class)
                        ->materializeFromSnapshot($companyId, $shift);

                    $created->push($shift);
                }
            }

            app(AuditLogger::class)->logCompany(
                companyId: $companyId,
                action: 'shifts.bulk_created',
                targetType: 'shift',
                targetId: $created->pluck('id')->implode(','),
                options: [
                    'metadata' => [
                        'category' => 'workforce.planning',
                        'template_id' => $template->id,
                        'employee_count' => count($employeeIds),
                        'shift_count' => $created->count(),
                    ],
                ],
            );

            return $created;
        });
    }
}
