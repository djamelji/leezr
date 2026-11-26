<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Department;
use App\Core\Workforce\ScheduleTemplate;
use App\Core\Workforce\WorkLocation;

class CreateScheduleTemplateUseCase
{
    public function execute(
        int $companyId,
        string $name,
        string $startTime,
        string $endTime,
        int $breakDurationMinutes = 0,
        ?string $color = null,
        ?int $workLocationId = null,
        ?string $code = null,
        ?string $icon = null,
        ?string $activityType = null,
        ?int $departmentId = null,
        ?int $coverageCategoryId = null,
        ?array $composition = null,
    ): ScheduleTemplate {
        $exists = ScheduleTemplate::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('name', $name)
            ->exists();

        if ($exists) {
            throw new \DomainException(__('workforce_errors.a_schedule_template_named_already_exists', ['p1' => $name]));
        }

        if ($workLocationId) {
            $location = WorkLocation::withoutGlobalScopes()
                ->where('id', $workLocationId)
                ->where('company_id', $companyId)
                ->first();

            if (! $location) {
                throw new \DomainException(__('workforce_errors.work_location_does_not_belong_to_this'));
            }
        }

        if ($departmentId) {
            $dept = Department::withoutGlobalScopes()
                ->where('id', $departmentId)
                ->where('company_id', $companyId)
                ->exists();

            if (! $dept) {
                throw new \DomainException(__('workforce_errors.department_does_not_belong_to_this_company'));
            }
        }

        $template = ScheduleTemplate::create([
            'company_id' => $companyId,
            'name' => $name,
            'code' => $code,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'break_duration_minutes' => $breakDurationMinutes,
            'color' => $color,
            'icon' => $icon,
            'activity_type' => $activityType,
            'coverage_category_id' => $coverageCategoryId,
            'work_location_id' => $workLocationId,
            'department_id' => $departmentId,
            // M1 (ADR-724) — composition (activités + pauses) déjà validée/normalisée par le contrôleur.
            'metadata' => $composition !== null ? ['composition' => $composition] : null,
        ]);

        app(AuditLogger::class)->logCompany(
            companyId: $companyId,
            action: 'schedule_template.created',
            targetType: 'schedule_template',
            targetId: (string) $template->id,
            options: [
                'metadata' => [
                    'category' => 'workforce.planning',
                    'name' => $name,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ],
            ],
        );

        return $template;
    }
}
