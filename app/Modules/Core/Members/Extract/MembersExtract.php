<?php

namespace App\Modules\Core\Members\Extract;

use App\Core\DataExtract\DataExtractProvider;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/** P1a — the company's members (the link of THIS company only ; never a password, token or session). */
final class MembersExtract implements DataExtractProvider
{
    public function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.members:members', scope: 'company', order: 20, format: 'csv', paths: ['members.csv'],
            columns: ['last_name', 'first_name', 'email', 'membership', 'role', 'access', 'joined_at'],
            sensitivity: 'personal', tables: ['memberships', 'users', 'company_roles'], temporal: null,
            permission: 'members.view&members.manage', // ADR-982 (O1) : e-mail and access state are the account facet (members.view alone shows names and roles only) : narrower than the screen, never wider
            // P1c-4 (ADR-966.30) — every column accounted for : members.csv keeps its historical format ; the account of the PERSON
            // (shared by all the person's companies) is individual, its secrets never leave
            sourceColumns: [
                'memberships' => ['user_id', 'company_id', 'role', 'company_role_id', 'suspended_at', 'acceptance_pending_at', 'created_at'],
                'users' => ['id', 'first_name', 'last_name', 'email'],
                'company_roles' => ['id', 'name'],
            ],
            excludedColumns: [
                'memberships' => ['id' => 'technical id', 'invitation_delivery_error' => 'technical mail delivery error message']
                    + array_fill_keys(['suspended_by', 'suspension_reason', 'invited_by', 'invitation_delivery_status', 'invitation_sent_at', 'invitation_expires_at', 'invitation_expired_at', 'updated_at'],
                        'exported by core.settings:fields_policies (members/memberships.csv)'),
                'users' => ['name' => 'derived : the legacy display name of the first and last names, exported',
                    'password' => 'secret : password hash (never exported)', 'remember_token' => 'secret : session token (never exported)',
                    'is_platform_admin' => 'platform internal : flag of the Platform\'s own staff']
                    + array_fill_keys(['email_verified_at', 'password_set_at', 'last_login_at', 'avatar', 'theme_preference', 'email_identity', 'created_at', 'updated_at'],
                        'individual : the person\'s own account, shared by all the companies of that person (an individual extraction, never a company archive)'),
                'company_roles' => array_fill_keys(['company_id', 'key', 'is_system', 'is_administrative', 'archetype', 'required_tags', 'field_config', 'doc_config', 'created_at', 'updated_at'],
                    'exported by core.roles:roles (organisation/roles.csv)'),
            ],
            columnTypes: ['last_name' => 'text?', 'first_name' => 'text?', 'email' => 'email', 'membership' => 'identifier', 'role' => 'text?',
                'access' => 'enum:active|suspended|invitation_pending', 'joined_at' => 'date'], // P1c-3 (ADR-966.27)
            produce: fn (Company $c, ExtractSink $sink) => $sink->csv('members.csv', 'members', ['last_name', 'first_name', 'email', 'membership', 'role', 'access', 'joined_at'], self::rows($c)),
        ),
            // MF-5 — individual exceptions to a member's role (granted / restricted rights, temporary or not, with history)
            new DatasetDefinition(key: 'core.members:access_exceptions', scope: 'company', order: 510, format: 'csv', paths: ['members/access-exceptions.csv'],
                columns: self::EXCEPTION_COLUMNS, sensitivity: 'standard', tables: ['membership_permission_adjustments'], temporal: null,
                permission: 'members.manage',
                sourceColumns: ['membership_permission_adjustments' => ['membership_id', 'permission_key', 'effect', 'reason', 'starts_at', 'ends_at', 'revoked_at', 'created_by', 'revoked_by', 'created_at']],
                excludedColumns: ['membership_permission_adjustments' => ['id' => 'technical id', 'company_id' => 'tenant key (implicit : the archive is one company)',
                    'expiry_notified_at' => 'technical : when the end was announced (audit + realtime)', 'updated_at' => 'technical timestamp']],
                columnTypes: ['email,granted_by,revoked_by' => 'email?', 'permission' => 'code', 'effect' => 'enum:grant|restrict', 'reason' => 'text?',
                    'starts_at,ends_at,revoked_at,created_at' => 'datetime_utc?'],
                references: ['members/access-exceptions.csv#permission' => 'organisation/permissions.csv#key'],
                produce: fn (Company $c, ExtractSink $sink) => $sink->csv('members/access-exceptions.csv', 'access_exceptions', self::EXCEPTION_COLUMNS, self::exceptions($c)),
            ),
        ];
    }

    private const EXCEPTION_COLUMNS = ['email', 'permission', 'effect', 'reason', 'starts_at', 'ends_at', 'revoked_at', 'granted_by', 'revoked_by', 'created_at'];

    private static function exceptions(Company $company): \Generator
    {
        $emails = fn (array $ids) => DB::table('users')->whereIn('id', array_filter($ids))->pluck('email', 'id');
        $rows = DB::table('membership_permission_adjustments as a')->join('memberships as m', 'm.id', '=', 'a.membership_id')
            ->where('a.company_id', $company->id)->orderBy('a.created_at')->get(['m.user_id', 'a.*']);
        $who = $emails($rows->pluck('user_id')->merge($rows->pluck('created_by'))->merge($rows->pluck('revoked_by'))->unique()->all());
        foreach ($rows as $r) {
            yield ['email' => $who[$r->user_id] ?? null, 'permission' => $r->permission_key, 'effect' => $r->effect, 'reason' => $r->reason,
                'starts_at' => $r->starts_at, 'ends_at' => $r->ends_at, 'revoked_at' => $r->revoked_at,
                'granted_by' => $who[$r->created_by] ?? null, 'revoked_by' => $who[$r->revoked_by] ?? null, 'created_at' => $r->created_at];
        }
    }

    private static function rows(Company $company): \Generator
    {
        $rows = DB::table('memberships')->join('users', 'users.id', '=', 'memberships.user_id')
            ->leftJoin('company_roles', 'company_roles.id', '=', 'memberships.company_role_id')
            ->where('memberships.company_id', $company->id)
            ->select('users.first_name', 'users.last_name', 'users.email', 'memberships.role', 'company_roles.name as role_name', 'memberships.suspended_at', 'memberships.acceptance_pending_at', 'memberships.created_at')
            ->orderBy('users.last_name')->cursor();
        foreach ($rows as $r) {
            yield ['last_name' => $r->last_name, 'first_name' => $r->first_name, 'email' => $r->email, 'membership' => $r->role, 'role' => $r->role_name,
                'access' => $r->suspended_at ? 'suspended' : ($r->acceptance_pending_at ? 'invitation_pending' : 'active'), 'joined_at' => substr((string) $r->created_at, 0, 10)];
        }
    }
}
