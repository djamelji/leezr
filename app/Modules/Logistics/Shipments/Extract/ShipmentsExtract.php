<?php

namespace App\Modules\Logistics\Shipments\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/** P1a — shipments of the company (assigned person, schedule in the company's wall clock — ADR-956). */
final class ShipmentsExtract implements DataExtractProvider
{
    // P1c-4 (ADR-966.30) — schema 2 : shipment_id, assigned_employee (key), created_by and updated_at appended (historical order kept)
    private const COLUMNS = ['reference', 'status', 'origin_address', 'destination_address', 'scheduled_at', 'assigned_to', 'notes', 'created_at',
        'shipment_id', 'assigned_employee', 'created_by', 'updated_at'];

    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'logistics_shipments:shipments', scope: 'company', order: 60, format: 'csv', paths: ['logistics/shipments.csv'], columns: self::COLUMNS,
            sensitivity: 'standard', tables: ['shipments'], temporal: 'created_at', schemaVersion: 2,
            permission: 'shipments.view', // ADR-982 (O1) : the shipments list (shipments.view_own is a self scope : it opens nothing here)
            sourceColumns: ['shipments' => ['id', 'company_id', 'created_by_user_id', 'assigned_to_user_id', 'assigned_employee_id', 'reference', 'status', 'origin_address', 'destination_address',
                'scheduled_at', 'notes', 'created_at', 'updated_at']],
            excludedColumns: ['shipments' => []],
            references: ['assigned_employee' => 'workforce/employees.csv#employee_number'],
            // P1c-3 (ADR-966.27) — the planned time is shown in the company time zone, the creation instant as recorded (UTC)
            columnTypes: ['reference' => 'identifier', 'status' => 'code', 'origin_address,destination_address' => 'text?', // P1c-4 : nullable in the schema (was declared required)
                'scheduled_at' => 'datetime_local?',
                'assigned_to,notes' => 'text?', 'created_at' => 'datetime_utc', 'shipment_id' => 'integer', 'assigned_employee' => 'identifier?', 'created_by' => 'text?', 'updated_at' => 'datetime_utc?'],
            produce: fn (Company $c, ExtractSink $sink) => $sink->csv('logistics/shipments.csv', 'shipments', self::COLUMNS, self::rows($c)))];
    }

    private static function rows(Company $company): \Generator
    {
        $zone = \App\Core\Workforce\ShiftTime::companyZone($company->id);
        $rows = DB::table('shipments as s')->leftJoin('users as u', 'u.id', '=', 's.assigned_to_user_id')->leftJoin('workforce_employees as e', 'e.id', '=', 's.assigned_employee_id')
            ->where('s.company_id', $company->id)
            ->leftJoin('users as c', 'c.id', '=', 's.created_by_user_id')
            ->select('s.reference', 's.status', 's.origin_address', 's.destination_address', 's.scheduled_at', 's.notes', 's.created_at', 'u.first_name', 'u.last_name', 'e.first_name as e_first_name', 'e.last_name as e_last_name',
                's.id as shipment_id', 's.assigned_employee_id', 's.updated_at', 'c.first_name as c_first_name', 'c.last_name as c_last_name')
            ->orderBy('s.created_at')->cursor();
        $keys = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($company->id);
        foreach ($rows as $r) {
            $name = $r->e_first_name !== null ? trim($r->e_first_name.' '.$r->e_last_name) : trim(($r->first_name ?? '').' '.($r->last_name ?? ''));
            yield ['assigned_to' => $name, 'created_at' => substr((string) $r->created_at, 0, 19), 'assigned_employee' => $keys[$r->assigned_employee_id] ?? '',
                'created_by' => trim(($r->c_first_name ?? '').' '.($r->c_last_name ?? '')), 'updated_at' => $r->updated_at === null ? null : substr((string) $r->updated_at, 0, 19),
                'scheduled_at' => $r->scheduled_at ? \Carbon\Carbon::parse($r->scheduled_at, 'UTC')->setTimezone($zone)->format('Y-m-d H:i:s') : null] + (array) $r;
        }
    }
}
