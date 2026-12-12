<?php

namespace Tests\Support;

use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;

/**
 * ADR-969.1 — a non-owner membership always carries a company role (production invariant : MySQL trigger, mirrored on
 * SQLite). A fixture that wants « a member without any permission » uses this explicit role — never a null role, a state the
 * production database refuses.
 */
final class TestRoles
{
    public static function withoutPermissions(Company|int $company): int
    {
        $companyId = $company instanceof Company ? $company->id : $company;

        return CompanyRole::firstOrCreate(
            ['company_id' => $companyId, 'key' => 'test-no-permission'],
            ['name' => 'Sans permission', 'is_system' => false, 'is_administrative' => false],
        )->id;
    }
}
