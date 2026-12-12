<?php

namespace App\Modules\Workforce\Referral\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\JsonProjection;
use App\Core\DataExtract\TableProjection;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-5b (ADR-966) — referrals : who referred whom, the candidate's consent (date, version) and the review ; the settings.
 * Anonymised referrals stay anonymised (the purge already happened). Never the candidate's link token.
 */
final class ReferralExtract implements DataExtractProvider
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    public function datasets(): array
    {
        $p = self::projections(new JsonProjection, fn () => '', fn () => '');
        $tables = array_map(fn ($x) => $x->table, array_values($p));

        return [new DatasetDefinition(key: 'workforce_referral:referrals', scope: 'business_perimeter', order: 250, format: 'csv', paths: array_map(fn ($f) => "workforce/referral/$f.csv", array_keys($p)),
            columns: array_values(array_unique(array_merge(...array_map(fn ($x) => $x->columns(), array_values($p))))), sensitivity: 'personal', permission: 'workforce.view', perimeter: \App\Modules\Workforce\Security\WorkforceAccess::perimeter('employee'),
            tables: $tables, sourceColumns: array_combine($tables, array_map(fn ($x) => $x->sources(), array_values($p))),
            excludedColumns: ['workforce_referrals' => self::TENANT + ['token_hash' => 'secret : the candidate\'s link (never exported)'], 'workforce_referral_settings' => self::TENANT],
            // P1c-3 bis (ADR-966.27)
            columnTypes: ['referral_id,settings_id,retention_days,link_days' => 'integer', 'referrer_employee' => 'identifier?', 'referrer' => 'text?', 'job_role_id,invitation_id' => 'integer?',
                'channel,status,mode' => 'code', 'consent_version' => 'code?', 'first_name,last_name,referred_name,referrer_note,candidate_message,review_note,info_request' => 'text?',
                'reward_note,reviewed_by,updated_by' => 'text?', 'email' => 'email?', 'phone' => 'identifier?', 'job_role_ids' => 'json?', 'notify_reviewers' => 'boolean',
                'consent_at,link_expires_at,reviewed_at,purge_after,anonymized_at,created_at,updated_at' => 'datetime_utc?'],
            references: ['referrer_employee' => 'workforce/employees.csv#employee_number', 'job_role_id' => 'workforce/organisation/job_roles.csv#job_role_id',
                'invitation_id' => 'workforce/hr/onboarding_invitations.csv#invitation_id'],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $employees = \App\Modules\Workforce\Employees\Extract\EmployeeKey::map($id);
        $names = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $id)
            ->get(['u.id', 'u.first_name', 'u.last_name'])->mapWithKeys(fn ($u) => [$u->id => trim($u->first_name.' '.$u->last_name)]);
        $json = new JsonProjection;
        foreach (self::projections($json, fn ($v) => $employees[$v] ?? '', fn ($v) => $names[$v] ?? '') as $file => $p) {
            $sink->csv("workforce/referral/$file.csv", "referral_$file", $p->columns(), $p->rows($id));
        }
        $json->declareDropped($sink);
    }

    /** @return array<string, TableProjection> */
    private static function projections(JsonProjection $json, callable $employee, callable $user): array
    {
        $yes = fn ($v) => $v === null ? '' : ($v ? 'yes' : 'no');

        return [
            'referrals' => new TableProjection('workforce_referrals', ['referral_id' => 'id', 'referrer' => ['referrer_user_id', $user], 'referrer_employee' => ['referrer_employee_id', $employee],
                'job_role_id' => 'job_role_id', 'channel' => 'channel', 'status' => 'status', 'first_name' => 'first_name', 'last_name' => 'last_name', 'referred_name' => 'referred_name',
                'email' => 'email', 'phone' => 'phone', 'referrer_note' => 'referrer_note', 'candidate_message' => 'candidate_message', 'consent_at' => 'consent_at',
                'consent_version' => 'consent_version', 'link_expires_at' => 'link_expires_at', 'reviewed_by' => ['reviewed_by', $user], 'reviewed_at' => 'reviewed_at',
                'review_note' => 'review_note', 'info_request' => 'info_request', 'invitation_id' => 'onboarding_invitation_id', 'purge_after' => 'purge_after',
                'anonymized_at' => 'anonymized_at', 'created_at' => 'created_at', 'updated_at' => 'updated_at']),
            'settings' => new TableProjection('workforce_referral_settings', ['mode' => 'mode', 'job_role_ids' => 'job_role_ids', 'notify_reviewers' => ['notify_reviewers', $yes],
                'reward_note' => 'reward_note', 'retention_days' => 'retention_days', 'link_days' => 'link_days', 'updated_by' => ['updated_by', $user], 'created_at' => 'created_at',
                'updated_at' => 'updated_at', 'settings_id' => 'id']),
        ];
    }
}
