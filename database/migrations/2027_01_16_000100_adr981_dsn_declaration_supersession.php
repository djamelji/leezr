<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-981 (lot E) — a DSN declaration is never deleted nor erased to be replaced : the new one is linked to it.
 *
 *  - supersedes_id : the declaration this one replaces (same company, same payroll run, set at insert, never changed) ;
 *    superseded_at : when it stopped being the operational declaration. Its business status (rejected…) is untouched.
 *  - ONE current declaration per company and run : current_run_key = payroll_run_id while not replaced, NULL once replaced
 *    (a VIRTUAL generated column, indexed : the same definition on MySQL/MariaDB and SQLite),
 *    unique with company_id. It replaces dsn_company_run_unique, which forced the deletion of a rejected declaration.
 *    One successor at most : supersedes_id is unique. No cycle : a successor only points to a row that already exists and
 *    is already replaced, and supersedes_id never changes afterwards.
 *  - the proof is kept in the database itself, whatever the write path (Eloquent, query builder, the former resetForRetry) :
 *    a replaced declaration is frozen ; an accepted or rejected one keeps its proof columns ; replacing one changes only
 *    superseded_at ; a submitted or accepted declaration cannot be replaced ; a transmitted or replaced or linked
 *    declaration cannot be deleted. Deleting a never-transmitted declaration stays possible (as before). A foreign-key
 *    cascade fires no trigger on MySQL : deleting the payroll run or the company that holds such a declaration is refused
 *    on the parent itself (same rule on SQLite).
 *
 * Additive : existing rows are not modified (all current). Reversible while no history exists ; with history, down()
 * refuses rather than delete proofs to restore the former one-per-run constraint.
 */
return new class extends Migration
{
    private const TABLE = 'workforce_dsn_declarations';

    /** what a terminal (accepted / rejected) declaration proves, and what replacing a declaration may not touch */
    private const PROOF_COLUMNS = ['company_id', 'payroll_run_id', 'declaration_type', 'period_month', 'status', 'payload_hash', 'file_path',
        'validation_errors', 'payload_snapshot', 'generated_by', 'generated_at', 'exported_by', 'exported_at', 'submission_reference', 'submitted_by',
        'submitted_at', 'gateway_driver', 'gateway_environment', 'technical_receipt_path', 'business_report_path', 'gateway_status', 'gateway_error_code',
        'gateway_error_message', 'gateway_metadata', 'last_polled_at', 'next_poll_at', 'attempt_count', 'created_at'];

    private const MSG_FROZEN = 'ADR-981: a superseded DSN declaration cannot be modified';

    private const MSG_LINK = 'ADR-981: the declaration a DSN declaration supersedes cannot be changed';

    private const MSG_PROOF = 'ADR-981: the proof of a DSN declaration cannot be modified';

    private const MSG_PENDING = 'ADR-981: a submitted or accepted DSN declaration cannot be superseded';

    private const MSG_BORN = 'ADR-981: a DSN declaration supersedes only a replaced declaration of the same company and payroll run';

    private const MSG_DELETE = 'ADR-981: a transmitted, superseded or superseding DSN declaration cannot be deleted';

    private const MSG_PARENT = 'ADR-981: a payroll run or company holding a transmitted, superseded or superseding DSN declaration cannot be deleted';

    /** a declaration the database keeps : the same rule as adr981_dsn_not_deleted, on the alias d */
    private const KEPT = "(d.superseded_at IS NOT NULL OR d.supersedes_id IS NOT NULL OR d.status IN ('submitted', 'accepted', 'rejected')
        OR d.submitted_at IS NOT NULL OR d.submission_reference IS NOT NULL)";

    public function up(): void
    {
        $driver = DB::getDriverName();
        $this->dropTriggers();

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unsignedBigInteger('supersedes_id')->nullable();
            $table->timestamp('superseded_at')->nullable();
        });
        // VIRTUAL on every engine : MySQL refuses a STORED column over a base column whose foreign key cascades (payroll_run_id),
        // SQLite cannot ALTER-add a stored one ; both maintain an index on a virtual column at every write
        $key = 'CASE WHEN superseded_at IS NULL THEN payroll_run_id ELSE NULL END';
        $type = $driver === 'mysql' ? 'BIGINT UNSIGNED' : 'INTEGER';
        DB::statement('ALTER TABLE '.self::TABLE." ADD COLUMN current_run_key {$type} GENERATED ALWAYS AS ({$key}) VIRTUAL");
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unique(['company_id', 'current_run_key'], 'dsn_current_per_run');
            $table->unique('supersedes_id', 'dsn_one_successor');
        });
        Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropUnique('dsn_company_run_unique'));

        $this->createTriggers($driver);
    }

    public function down(): void
    {
        $history = DB::table(self::TABLE)->where(fn ($q) => $q->whereNotNull('superseded_at')->orWhereNotNull('supersedes_id'))->count();
        if ($history > 0) {
            throw new \RuntimeException("ADR-981 rollback refused : {$history} DSN declaration(s) carry a replacement history ; restoring one declaration per run would delete proofs.");
        }
        $this->dropTriggers();
        Schema::table(self::TABLE, fn (Blueprint $table) => $table->unique(['company_id', 'payroll_run_id'], 'dsn_company_run_unique'));
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropUnique('dsn_current_per_run');
            $table->dropUnique('dsn_one_successor');
        });
        Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn('current_run_key'));
        Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn(['supersedes_id', 'superseded_at']));
    }

    private function createTriggers(string $driver): void
    {
        $t = self::TABLE;
        if ($driver === 'mysql') {
            $changed = implode(' OR ', array_map(fn ($c) => "NOT (NEW.`{$c}` <=> OLD.`{$c}`)", self::PROOF_COLUMNS));
            DB::unprepared("CREATE TRIGGER adr981_dsn_born BEFORE INSERT ON {$t} FOR EACH ROW BEGIN
                IF NEW.superseded_at IS NOT NULL OR (NEW.supersedes_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM {$t} p WHERE p.id = NEW.supersedes_id
                    AND p.company_id = NEW.company_id AND p.payroll_run_id = NEW.payroll_run_id AND p.superseded_at IS NOT NULL))
                THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MSG_BORN."'; END IF; END");
            DB::unprepared("CREATE TRIGGER adr981_dsn_kept BEFORE UPDATE ON {$t} FOR EACH ROW BEGIN
                IF OLD.superseded_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MSG_FROZEN."'; END IF;
                IF NOT (NEW.supersedes_id <=> OLD.supersedes_id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MSG_LINK."'; END IF;
                IF NEW.superseded_at IS NOT NULL AND OLD.status IN ('submitted', 'accepted') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MSG_PENDING."'; END IF;
                IF (OLD.status IN ('accepted', 'rejected') OR NEW.superseded_at IS NOT NULL) AND ({$changed})
                THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MSG_PROOF."'; END IF; END");
            DB::unprepared("CREATE TRIGGER adr981_dsn_not_deleted BEFORE DELETE ON {$t} FOR EACH ROW BEGIN
                IF OLD.superseded_at IS NOT NULL OR OLD.supersedes_id IS NOT NULL OR OLD.status IN ('submitted', 'accepted', 'rejected')
                    OR OLD.submitted_at IS NOT NULL OR OLD.submission_reference IS NOT NULL
                THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MSG_DELETE."'; END IF; END");
            // a foreign-key cascade fires no trigger on MySQL : the parents are guarded themselves
            foreach (['workforce_payroll_runs' => 'payroll_run_id', 'companies' => 'company_id'] as $parent => $fk) {
                DB::unprepared("CREATE TRIGGER adr981_{$parent}_keeps_dsn BEFORE DELETE ON {$parent} FOR EACH ROW BEGIN
                    IF EXISTS (SELECT 1 FROM {$t} d WHERE d.{$fk} = OLD.id AND ".self::KEPT.")
                    THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MSG_PARENT."'; END IF; END");
            }
        } elseif ($driver === 'sqlite') {
            $changed = implode(' OR ', array_map(fn ($c) => "NEW.\"{$c}\" IS NOT OLD.\"{$c}\"", self::PROOF_COLUMNS));
            DB::unprepared("CREATE TRIGGER adr981_dsn_born BEFORE INSERT ON {$t} FOR EACH ROW
                WHEN NEW.superseded_at IS NOT NULL OR (NEW.supersedes_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM {$t} p WHERE p.id = NEW.supersedes_id
                    AND p.company_id = NEW.company_id AND p.payroll_run_id = NEW.payroll_run_id AND p.superseded_at IS NOT NULL))
                BEGIN SELECT RAISE(ABORT, '".self::MSG_BORN."'); END");
            DB::unprepared("CREATE TRIGGER adr981_dsn_kept BEFORE UPDATE ON {$t} FOR EACH ROW BEGIN
                SELECT RAISE(ABORT, '".self::MSG_FROZEN."') WHERE OLD.superseded_at IS NOT NULL;
                SELECT RAISE(ABORT, '".self::MSG_LINK."') WHERE NEW.supersedes_id IS NOT OLD.supersedes_id;
                SELECT RAISE(ABORT, '".self::MSG_PENDING."') WHERE NEW.superseded_at IS NOT NULL AND OLD.status IN ('submitted', 'accepted');
                SELECT RAISE(ABORT, '".self::MSG_PROOF."') WHERE (OLD.status IN ('accepted', 'rejected') OR NEW.superseded_at IS NOT NULL) AND ({$changed}); END");
            DB::unprepared("CREATE TRIGGER adr981_dsn_not_deleted BEFORE DELETE ON {$t} FOR EACH ROW
                WHEN OLD.superseded_at IS NOT NULL OR OLD.supersedes_id IS NOT NULL OR OLD.status IN ('submitted', 'accepted', 'rejected')
                    OR OLD.submitted_at IS NOT NULL OR OLD.submission_reference IS NOT NULL
                BEGIN SELECT RAISE(ABORT, '".self::MSG_DELETE."'); END");
            // same guard as MySQL (where a cascade fires no trigger) : the same message, whichever engine
            foreach (['workforce_payroll_runs' => 'payroll_run_id', 'companies' => 'company_id'] as $parent => $fk) {
                DB::unprepared("CREATE TRIGGER adr981_{$parent}_keeps_dsn BEFORE DELETE ON {$parent} FOR EACH ROW
                    WHEN EXISTS (SELECT 1 FROM {$t} d WHERE d.{$fk} = OLD.id AND ".self::KEPT.")
                    BEGIN SELECT RAISE(ABORT, '".self::MSG_PARENT."'); END");
            }
        }
    }

    private function dropTriggers(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'sqlite'], true)) {
            foreach (['adr981_dsn_born', 'adr981_dsn_kept', 'adr981_dsn_not_deleted', 'adr981_workforce_payroll_runs_keeps_dsn', 'adr981_companies_keeps_dsn'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
    }
};
