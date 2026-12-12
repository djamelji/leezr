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
            columnTypes: ['last_name' => 'text?', 'first_name' => 'text?', 'email' => 'email', 'membership' => 'identifier', 'role' => 'text?',
                'access' => 'enum:active|suspended|invitation_pending', 'joined_at' => 'date'], // P1c-3 (ADR-966.27)
            produce: fn (Company $c, ExtractSink $sink) => $sink->csv('members.csv', 'members', ['last_name', 'first_name', 'email', 'membership', 'role', 'access', 'joined_at'], self::rows($c)),
        )];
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
