<?php

namespace App\Modules\Workforce\Planning\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-5a (ADR-966) — the planning configuration and detail beyond the shifts of the historical archive : work locations,
 * coverage categories and needs, shift templates and activity presets, week templates, scheduled activities, shift swaps.
 * Ids are kept so the files join each other ; people are named by employee number (employees.csv) or by name (members).
 * The QR secret of a work location never leaves ; the undo/redo stack of the planning editor is technical.
 */
final class PlanningExtract implements DataExtractProvider
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const PROVENANCE = ['provenance.code', 'provenance.source', 'provenance.version', 'provenance.jobdomain'];

    /** a shift template's composition : its breaks and activities, offsets relative to the start */
    private const COMPOSITION = ['composition.schema_version', 'composition.breaks.*.id', 'composition.breaks.*.offset_minutes', 'composition.breaks.*.duration_minutes', 'composition.activities.*.id',
        'composition.activities.*.label', 'composition.activities.*.priority', 'composition.activities.*.preset_id', 'composition.activities.*.activity_type',
        'composition.activities.*.non_exclusive', 'composition.activities.*.offset_minutes', 'composition.activities.*.duration_minutes', 'composition.activities.*.work_location_id',
        'composition.activities.*.coverage_category_id'];

    public function datasets(): array
    {
        $projections = self::projections(new JsonProjection, fn () => '', fn () => '', fn () => '');
        $excluded = [
            'workforce_work_locations' => self::TENANT + ['qr_secret' => 'secret : signs the clock-in QR code (never exported)'],
            'workforce_shift_swaps' => self::TENANT + ['lock_version' => 'technical optimistic-lock counter'],
        ];

        return [new DatasetDefinition(key: 'workforce_planning:planning', scope: 'business_perimeter', order: 220, format: 'csv',
            paths: array_map(fn ($f) => "workforce/planning/$f.csv", array_keys($projections)),
            columns: array_values(array_unique(array_merge(...array_map(fn ($p) => $p->columns(), array_values($projections))))),
            sensitivity: 'personal', permission: 'workforce.planning_view', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('planning'),
            tables: array_map(fn ($p) => $p->table, array_values($projections)),
            sourceColumns: array_combine(array_map(fn ($p) => $p->table, array_values($projections)), array_map(fn ($p) => $p->sources(), array_values($projections))),
            excludedColumns: array_combine(array_map(fn ($p) => $p->table, array_values($projections)),
                array_map(fn ($p) => $excluded[$p->table] ?? self::TENANT, array_values($projections))),
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $employees = DB::table('workforce_employees')->where('company_id', $id)->pluck('employee_number', 'id');
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $departments = DB::table('workforce_departments')->where('company_id', $id)->pluck('name', 'id');
        $json = new JsonProjection;
        foreach (self::projections($json, fn ($v) => $employees[$v] ?? '', fn ($v) => $names[$v] ?? '', fn ($v) => $departments[$v] ?? '') as $file => $p) {
            $sink->csv("workforce/planning/$file.csv", "planning_$file", $p->columns(), $p->rows($id));
        }
        $json->declareDropped($sink);
    }

    /** @return array<string, TableProjection> */
    private static function projections(JsonProjection $json, callable $employee, callable $user, callable $department): array
    {
        $yes = fn ($v) => $v === null ? '' : ($v ? 'yes' : 'no');
        $meta = fn (string $table, array $keys = self::PROVENANCE) => ['metadata', fn ($v) => $json->keep($v, $keys, "$table.metadata")];
        $t = fn (string $table, array $map, array $order = ['id']) => new TableProjection($table, $map, $order);

        return [
            'work_locations' => $t('workforce_work_locations', ['location_id' => 'id', 'establishment_id' => 'establishment_id', 'name' => 'name', 'type' => 'type', 'client_name' => 'client_name',
                'client_reference' => 'client_reference', 'address' => 'address', 'timezone' => 'timezone', 'latitude' => 'latitude', 'longitude' => 'longitude', 'geo_radius_m' => 'geo_radius_m',
                'enabled' => ['enabled', $yes], 'sort_order' => 'sort_order', 'metadata' => $meta('workforce_work_locations', []), 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'coverage_categories' => $t('workforce_coverage_categories', ['category_id' => 'id', 'code' => 'code', 'name' => 'name', 'color' => 'color', 'resource_type' => 'resource_type',
                'enabled' => ['enabled', $yes], 'department' => ['department_id', $department], 'conditions' => 'conditions', 'sort_order' => 'sort_order',
                'metadata' => $meta('workforce_coverage_categories'), 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'coverage_requirements' => $t('workforce_coverage_requirements', ['requirement_id' => 'id', 'name' => 'label', 'date' => 'date', 'day_of_week' => 'day_of_week',
                'start_time' => 'start_time', 'end_time' => 'end_time', 'department' => ['department_id', $department], 'location_id' => 'work_location_id', 'activity_type' => 'activity_type',
                'category_id' => 'coverage_category_id', 'headcount' => 'headcount', 'priority' => 'priority', 'source' => 'source', 'enabled' => ['enabled', $yes],
                'metadata' => $meta('workforce_coverage_requirements', []), 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'shift_templates' => $t('workforce_schedule_templates', ['template_id' => 'id', 'name' => 'name', 'code' => 'code', 'start_time' => 'start_time', 'end_time' => 'end_time',
                'break_minutes' => 'break_duration_minutes', 'color' => 'color', 'icon' => 'icon', 'activity_type' => 'activity_type', 'category_id' => 'coverage_category_id',
                'location_id' => 'work_location_id', 'department' => ['department_id', $department], 'enabled' => ['enabled', $yes], 'sort_order' => 'sort_order',
                'metadata' => $meta('workforce_schedule_templates', [...self::PROVENANCE, ...self::COMPOSITION]), 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'activity_presets' => $t('workforce_activity_presets', ['preset_id' => 'id', 'name' => 'name', 'code' => 'code', 'activity_type' => 'activity_type',
                'category_id' => 'coverage_category_id', 'location_id' => 'work_location_id', 'duration_minutes' => 'default_duration_minutes', 'priority' => 'priority',
                'non_exclusive' => ['non_exclusive', $yes], 'color' => 'color', 'icon' => 'icon', 'description' => 'description', 'enabled' => ['enabled', $yes], 'sort_order' => 'sort_order',
                'metadata' => $meta('workforce_activity_presets'), 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'week_templates' => $t('workforce_week_templates', ['week_template_id' => 'id', 'name' => 'name', 'description' => 'description', 'strategy' => 'strategy', 'scope' => 'scope',
                'department' => ['department_id', $department], 'location_id' => 'work_location_id', 'enabled' => ['enabled', $yes], 'schema_version' => 'schema_version',
                'sort_order' => 'sort_order', 'metadata' => $meta('workforce_week_templates'), 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'week_template_lines' => $t('workforce_week_template_lines', ['line_id' => 'id', 'week_template_id' => 'week_template_id', 'day_index' => 'day_index',
                'template_id' => 'schedule_template_id', 'kind' => 'kind', 'employee' => ['employee_id', $employee], 'headcount' => 'headcount', 'location_id' => 'work_location_id',
                'department' => ['department_id', $department], 'category_id' => 'coverage_category_id', 'sort_order' => 'sort_order',
                'metadata' => $meta('workforce_week_template_lines', []), 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['week_template_id', 'day_index', 'id']),
            'activities' => $t('workforce_scheduled_activities', ['activity_id' => 'id', 'shift_id' => 'shift_id', 'employee' => ['employee_id', $employee], 'template_id' => 'schedule_template_id',
                'location_id' => 'work_location_id', 'activity_type' => 'activity_type', 'category_id' => 'coverage_category_id', 'name' => 'label', 'start_at' => 'start_at', 'end_at' => 'end_at',
                'status' => 'status', 'priority' => 'priority', 'source' => 'source', 'notes' => 'notes', 'subject' => ['subject_type', fn ($v, $r) => $v ? "$v#$r->subject_id" : '', ['subject_id']], 'metadata' => $meta('workforce_scheduled_activities', []), 'created_at' => 'created_at', 'updated_at' => 'updated_at'], ['start_at', 'id']),
            'swaps' => $t('workforce_shift_swaps', ['swap_id' => 'id', 'type' => 'type', 'shift_id' => 'shift_id', 'shift_version' => 'shift_version',
                'requester' => ['requester_employee_id', $employee], 'target' => ['target_employee_id', $employee], 'target_shift_id' => 'target_shift_id',
                'target_shift_version' => 'target_shift_version', 'status' => 'status', 'message' => 'message', 'decision_reason' => 'decision_reason', 'decided_by' => ['decided_by', $user],
                'accepted_at' => 'accepted_at', 'decided_at' => 'decided_at', 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
        ];
    }
}
