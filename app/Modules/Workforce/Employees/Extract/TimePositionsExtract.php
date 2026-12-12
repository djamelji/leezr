<?php

namespace App\Modules\Workforce\Employees\Extract;

use App\Core\Audit\AuditLogger;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use App\Modules\Workforce\Security\WorkforceAccess;
use Illuminate\Support\Facades\DB;

/**
 * P1b-7d (ADR-966.14) — the positions of the punches (coordinates, accuracy, zone verdict, site), SENSITIVE (geolocation) :
 * closed by default ; workforce.time_geo_view on the whole company's time (perimeter 'time'), as
 * TimePolicyController::position. Like every consultation there, the export of the coordinates is logged
 * (workforce.time_position.exported). Positions already purged (purge_after) are gone : never restored.
 */
final class TimePositionsExtract
{
    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        $p = self::projection(fn () => '');

        return [new DatasetDefinition(key: 'workforce:time_positions', scope: 'business_perimeter', order: 500, format: 'csv', paths: ['workforce/time/positions.csv'], columns: $p->columns(),
            sensitivity: 'sensitive', permission: 'workforce.time_geo_view', perimeter: WorkforceAccess::perimeter('time'),
            tables: ['workforce_time_entry_positions'], sourceColumns: ['workforce_time_entry_positions' => $p->sources()],
            columnTypes: ['time_entry_id' => 'integer', 'employee' => 'identifier?', 'event,zone_status' => 'code', 'latitude,longitude' => 'decimal?', 'accuracy_m,work_location_id' => 'integer?',
                'device_at' => 'datetime_utc?', 'received_at' => 'datetime_utc', 'purge_after' => 'date', 'created_at,updated_at' => 'datetime_utc?'], // P1c-3 (ADR-966.27)
            references: ['work_location_id' => 'workforce/planning/work_locations.csv#location_id', 'employee' => 'workforce/employees.csv#employee_number'],
            excludedColumns: ['workforce_time_entry_positions' => ['company_id' => 'tenant key (implicit : the archive is one company)', 'id' => 'technical id']],
            produce: function (Company $c, ExtractSink $sink) {
                // ADR-974 (P1c-5.3) : only the time entries that HAVE positions are resolved (it loaded every time entry of the
                // company — 255 MB for 0 position at 500 000 entries)
                $employees = DB::table('workforce_time_entries as t')->join('workforce_employees as e', 'e.id', '=', 't.employee_id')->where('t.company_id', $c->id)
                    ->whereIn('t.id', DB::table('workforce_time_entry_positions')->where('company_id', $c->id)->select('time_entry_id'))
                    ->get(['t.id', 'e.id as eid', 'e.employee_number'])->mapWithKeys(fn ($r) => [$r->id => EmployeeKey::of($r->employee_number, $r->eid)]);
                $x = self::projection(fn ($v) => $employees[$v] ?? '');
                $n = 0;
                $sink->csv('workforce/time/positions.csv', 'time_positions', $x->columns(), (function () use ($x, $c, &$n) {
                    foreach ($x->rows($c->id) as $row) {
                        $n++;
                        yield $row;
                    }
                })());
                app(AuditLogger::class)->logCompany($c->id, 'workforce.time_position.exported', 'company', (string) $c->id,
                    ['metadata' => ['category' => 'workforce.time', 'positions' => $n, 'recipient_user_id' => $sink->holderId]]);
            })];
    }

    private static function projection(callable $employee): TableProjection
    {
        return new TableProjection('workforce_time_entry_positions', ['time_entry_id' => 'time_entry_id', 'employee' => ['time_entry_id', $employee], 'event' => 'event',
            'latitude' => 'latitude', 'longitude' => 'longitude', 'accuracy_m' => 'accuracy_m', 'zone_status' => 'zone_status', 'work_location_id' => 'work_location_id',
            'device_at' => 'device_at', 'received_at' => 'received_at', 'purge_after' => 'purge_after', 'created_at' => 'created_at', 'updated_at' => 'updated_at'],
            ['time_entry_id', 'id']);
    }
}
