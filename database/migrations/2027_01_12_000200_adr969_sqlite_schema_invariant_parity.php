<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-969.1 — schema invariant parity. Three production invariants were enforced on MySQL only (SQLite cannot ALTER a
 * column), so a fixture violating them passed the SQLite suite and failed only on MySQL :
 *   - companies.jobdomain_key NOT NULL (2026_03_01_300002) ;
 *   - memberships.role ∈ {owner, user} (2026_02_25_200001, enum) ;
 *   - a non-owner membership has a company_role_id (2026_02_25_200002, trigger).
 * On SQLite the same rules are enforced with triggers, so both engines refuse the same rows. No effect on MySQL.
 * One MySQL exception is mirrored too : a foreign-key action never fires a MySQL trigger, so deleting a company role
 * (memberships.company_role_id ON DELETE SET NULL) does leave non-owner members without a role — the state the
 * EnsureCompanyAccess middleware defends against. The SQLite update trigger lets that one case through.
 */
return new class extends Migration
{
    private const TRIGGERS = [
        'adr969_companies_jobdomain_insert' => "BEFORE INSERT ON companies FOR EACH ROW WHEN NEW.jobdomain_key IS NULL BEGIN SELECT RAISE(ABORT, 'companies.jobdomain_key cannot be null'); END",
        'adr969_companies_jobdomain_update' => "BEFORE UPDATE OF jobdomain_key ON companies FOR EACH ROW WHEN NEW.jobdomain_key IS NULL BEGIN SELECT RAISE(ABORT, 'companies.jobdomain_key cannot be null'); END",
        'adr969_memberships_role_insert' => "BEFORE INSERT ON memberships FOR EACH ROW WHEN NEW.role IS NULL OR NEW.role NOT IN ('owner', 'user') BEGIN SELECT RAISE(ABORT, 'Data truncated for column role'); END",
        'adr969_memberships_role_update' => "BEFORE UPDATE OF role ON memberships FOR EACH ROW WHEN NEW.role IS NULL OR NEW.role NOT IN ('owner', 'user') BEGIN SELECT RAISE(ABORT, 'Data truncated for column role'); END",
        'adr969_memberships_require_role_insert' => "BEFORE INSERT ON memberships FOR EACH ROW WHEN NEW.role != 'owner' AND NEW.company_role_id IS NULL BEGIN SELECT RAISE(ABORT, 'Non-owner membership must have a company_role_id'); END",
        'adr969_memberships_require_role_update' => "BEFORE UPDATE ON memberships FOR EACH ROW WHEN NEW.role != 'owner' AND NEW.company_role_id IS NULL AND NOT (OLD.company_role_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM company_roles WHERE id = OLD.company_role_id)) BEGIN SELECT RAISE(ABORT, 'Non-owner membership must have a company_role_id'); END",
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }
        foreach (self::TRIGGERS as $name => $body) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared("CREATE TRIGGER {$name} {$body}");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }
        foreach (array_keys(self::TRIGGERS) as $name) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
        }
    }
};
