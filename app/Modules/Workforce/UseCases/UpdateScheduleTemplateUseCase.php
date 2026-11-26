<?php

namespace App\Modules\Workforce\UseCases;

use App\Core\Audit\AuditLogger;
use App\Core\Workforce\Department;
use App\Core\Workforce\ScheduleTemplate;
use App\Core\Workforce\WorkLocation;

class UpdateScheduleTemplateUseCase
{
    public function execute(ScheduleTemplate $template, array $data): ScheduleTemplate
    {
        if (isset($data['name']) && $data['name'] !== $template->name) {
            $exists = ScheduleTemplate::withoutGlobalScopes()
                ->where('company_id', $template->company_id)
                ->where('name', $data['name'])
                ->where('id', '!=', $template->id)
                ->exists();

            if ($exists) {
                throw new \DomainException(__('workforce_errors.a_schedule_template_named_already_exists', ['p1' => $data['name']]));
            }
        }

        if (isset($data['work_location_id']) && $data['work_location_id'] !== null) {
            $location = WorkLocation::withoutGlobalScopes()
                ->where('id', $data['work_location_id'])
                ->where('company_id', $template->company_id)
                ->first();

            if (! $location) {
                throw new \DomainException(__('workforce_errors.work_location_does_not_belong_to_this'));
            }
        }

        if (isset($data['department_id']) && $data['department_id'] !== null) {
            $dept = Department::withoutGlobalScopes()
                ->where('id', $data['department_id'])
                ->where('company_id', $template->company_id)
                ->exists();

            if (! $dept) {
                throw new \DomainException(__('workforce_errors.department_does_not_belong_to_this_company'));
            }
        }

        $before = $template->only(['name', 'start_time', 'end_time', 'break_duration_minutes', 'enabled']);

        $template->fill(collect($data)->only([
            'name', 'code', 'start_time', 'end_time', 'break_duration_minutes',
            'color', 'icon', 'activity_type', 'coverage_category_id', 'work_location_id', 'department_id',
            'enabled', 'sort_order', 'metadata',
        ])->toArray());

        $template->save();

        app(AuditLogger::class)->logCompany(
            companyId: $template->company_id,
            action: 'schedule_template.updated',
            targetType: 'schedule_template',
            targetId: (string) $template->id,
            options: [
                'diffBefore' => $before,
                'diffAfter' => $template->only(['name', 'start_time', 'end_time', 'break_duration_minutes', 'enabled']),
                'metadata' => ['category' => 'workforce.planning'],
            ],
        );

        return $template;
    }
}
