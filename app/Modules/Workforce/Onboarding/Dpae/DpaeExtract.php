<?php

namespace App\Modules\Workforce\Onboarding\Dpae;

use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\Models\Company;
use App\Modules\Workforce\Employees\Extract\EmployeeKey;
use Illuminate\Support\Facades\DB;

/**
 * M-D.2 — the DPAE statements of the hirings (manual formality : the day stated, the organisation's reference, the proof,
 * the author, the corrections). Personal data of the people hired, within the hiring perimeter (workforce.manage, the
 * right the hiring file requires) ; the proofs are delivered with them.
 */
final class DpaeExtract
{
    public const COLUMNS = ['record_id', 'employee', 'invitation_id', 'declared_on', 'reference', 'note', 'corrects_id', 'proof_file', 'proof_file_status', 'actor', 'created_at'];

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        return [new DatasetDefinition(key: 'workforce:dpae', scope: 'business_perimeter', order: 245, format: 'csv', paths: ['workforce/hr/dpae.csv', 'workforce/hr/dpae/*'],
            columns: self::COLUMNS, sensitivity: 'personal', permission: 'workforce.manage', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('employee'),
            tables: ['workforce_dpae_records'], withFiles: true,
            sourceColumns: ['workforce_dpae_records' => ['id', 'employee_id', 'onboarding_invitation_id', 'declared_on', 'reference', 'note', 'corrects_id', 'proof_path', 'proof_scanned_at', 'actor_id', 'created_at']],
            excludedColumns: ['workforce_dpae_records' => ['company_id' => 'tenant key (implicit : the archive is one company)', 'proof_scan_engine' => 'technical antivirus data']],
            columnTypes: ['record_id' => 'integer', 'invitation_id,corrects_id' => 'integer?', 'employee' => 'identifier', 'declared_on' => 'date',
                'reference,proof_file' => 'identifier?', 'proof_file_status' => 'code?', 'note,actor' => 'text?', 'created_at' => 'datetime_utc?'],
            references: ['employee' => 'workforce/employees.csv#employee_number', 'invitation_id' => 'workforce/hr/onboarding_invitations.csv#invitation_id',
                'corrects_id' => 'workforce/hr/dpae.csv#record_id'],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $employees = EmployeeKey::map($id);
        $names = DB::table('users')->whereIn('id', DB::table('workforce_dpae_records')->where('company_id', $id)->select('actor_id'))
            ->get(['id', 'first_name', 'last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $files = new FileInclusion($sink, $id, ['workforce/dpae/{company}/']);
        $sink->csv('workforce/hr/dpae.csv', 'hr_dpae', self::COLUMNS, (function () use ($id, $employees, $names, $files) {
            foreach (DB::table('workforce_dpae_records')->where('company_id', $id)->orderBy('id')->cursor() as $r) {
                $target = "workforce/hr/dpae/{$r->id}/".basename((string) $r->proof_path);
                // M-D.2 : a proof without antivirus verdict is never delivered (counted as withheld by policy)
                $state = $r->proof_scanned_at ? $files->include($r->proof_path, null, $target) : $files->withhold(FileInclusion::POLICY);
                yield ['record_id' => $r->id, 'employee' => $employees[$r->employee_id] ?? EmployeeKey::of(null, $r->employee_id), 'invitation_id' => $r->onboarding_invitation_id,
                    'declared_on' => $r->declared_on, 'reference' => $r->reference, 'note' => $r->note, 'corrects_id' => $r->corrects_id,
                    'proof_file' => $state === FileInclusion::INCLUDED ? $target : '', 'proof_file_status' => $state, 'actor' => $names[$r->actor_id] ?? '', 'created_at' => $r->created_at];
            }
        })());
        $files->declare('dpae', 'DPAE proof', 'workforce/hr/dpae.csv');
    }
}
