<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-977 — what a payroll export recorded is frozen once the run is exported, in the database itself : a model event
 * never fires for a query-builder write (the export writes its line payloads that way), so the rule is enforced where
 * every write path meets it. Only UPDATEs of the recorded columns are refused ; the run's other columns (metadata…),
 * a recompute or a reopen BEFORE export, the export itself and deletions are untouched. Same rule on MySQL and SQLite
 * (the precedents : 2026_02_25_200002 and ADR-969.1). Additive and reversible ; existing rows are not modified.
 */
return new class extends Migration
{
    /** must match PayrollRun::FROZEN_ONCE_EXPORTED */
    private const RUN_COLUMNS = ['status', 'export_format', 'export_path', 'exported_at', 'exported_by', 'exported_snapshot', 'policy_snapshot'];

    private const LINE_COLUMNS = ['export_payload', 'compensation_snapshot', 'timesheet_snapshot'];

    private const RUN_MESSAGE = 'ADR-977: an exported payroll run cannot be modified';

    private const LINE_MESSAGE = 'ADR-977: a line of an exported payroll run cannot be modified';

    public function up(): void
    {
        $driver = DB::getDriverName();
        $this->drop();
        if ($driver === 'mysql') {
            $run = implode(' OR ', array_map(fn ($c) => "NOT (NEW.`{$c}` <=> OLD.`{$c}`)", self::RUN_COLUMNS));
            $line = implode(' OR ', array_map(fn ($c) => "NOT (NEW.`{$c}` <=> OLD.`{$c}`)", self::LINE_COLUMNS));
            DB::unprepared("CREATE TRIGGER adr977_payroll_run_frozen BEFORE UPDATE ON workforce_payroll_runs FOR EACH ROW BEGIN
                IF OLD.status = 'exported' AND ({$run}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::RUN_MESSAGE."'; END IF; END");
            DB::unprepared("CREATE TRIGGER adr977_payroll_line_frozen BEFORE UPDATE ON workforce_payroll_lines FOR EACH ROW BEGIN
                IF ({$line}) AND EXISTS (SELECT 1 FROM workforce_payroll_runs r WHERE r.id = OLD.payroll_run_id AND r.status = 'exported')
                THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::LINE_MESSAGE."'; END IF; END");
        } elseif ($driver === 'sqlite') {
            $run = implode(' OR ', array_map(fn ($c) => "NEW.\"{$c}\" IS NOT OLD.\"{$c}\"", self::RUN_COLUMNS));
            $line = implode(' OR ', array_map(fn ($c) => "NEW.\"{$c}\" IS NOT OLD.\"{$c}\"", self::LINE_COLUMNS));
            DB::unprepared("CREATE TRIGGER adr977_payroll_run_frozen BEFORE UPDATE ON workforce_payroll_runs FOR EACH ROW
                WHEN OLD.status = 'exported' AND ({$run}) BEGIN SELECT RAISE(ABORT, '".self::RUN_MESSAGE."'); END");
            DB::unprepared("CREATE TRIGGER adr977_payroll_line_frozen BEFORE UPDATE ON workforce_payroll_lines FOR EACH ROW
                WHEN ({$line}) AND EXISTS (SELECT 1 FROM workforce_payroll_runs r WHERE r.id = OLD.payroll_run_id AND r.status = 'exported')
                BEGIN SELECT RAISE(ABORT, '".self::LINE_MESSAGE."'); END");
        }
    }

    public function down(): void
    {
        $this->drop();
    }

    private function drop(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'sqlite'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS adr977_payroll_run_frozen');
            DB::unprepared('DROP TRIGGER IF EXISTS adr977_payroll_line_frozen');
        }
    }
};
