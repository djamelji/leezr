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
            excludedColumns: ['workforce_time_entry_positions' => ['company_id' => 'tenant key (implicit : the archive is one company)', 'id' => 'technical id']],
            produce: function (Company $c, ExtractSink $sink) {
                $employees = DB::table('workforce_time_entries as t')->join('workforce_employees as e', 'e.id', '=', 't.employee_id')->where('t.company_id', $c->id)
                    ->pluck('e.employee_number', 't.id');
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
