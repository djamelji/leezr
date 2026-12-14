<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M-D.2 (2026-12-14) — the answers of the organisation and the decisions about a DSN declaration, APPEND-ONLY : every
 * receipt, acceptance, rejection, uncertain transmission, polling timeout, late answer and controlled resolution is a
 * new row, never an update nor a deletion (enforced in the database, whatever the write path). The declaration keeps
 * its own state (ADR-981 untouched) ; this is its history. Additive, no existing row modified.
 */
return new class extends Migration
{
    private const TABLE = 'workforce_dsn_gateway_returns';

    private const MSG = 'M-D.2: the history of a DSN declaration is append-only';

    public function up(): void
    {
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('dsn_declaration_id')->constrained('workforce_dsn_declarations')->restrictOnDelete();
            $table->string('kind', 30);               // aee | cco | ban | pending | transmission_uncertain | poll_timeout | resolution
            $table->boolean('late')->default(false);  // an answer received after the polling timeout
            $table->string('source', 20);             // gateway | operator
            $table->string('gateway_status', 30)->nullable();
            $table->string('decision', 30)->nullable(); // resolution : received | not_received | accepted | rejected
            $table->string('reference', 120)->nullable();
            $table->string('report_path')->nullable();
            $table->string('proof_path')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('created_at')->nullable();
            $table->index(['dsn_declaration_id', 'id']);
        });

        $t = self::TABLE;
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER md2_dsn_returns_no_update BEFORE UPDATE ON {$t} FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MSG."'; END");
            DB::unprepared("CREATE TRIGGER md2_dsn_returns_no_delete BEFORE DELETE ON {$t} FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MSG."'; END");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER md2_dsn_returns_no_update BEFORE UPDATE ON {$t} FOR EACH ROW BEGIN SELECT RAISE(ABORT, '".self::MSG."'); END");
            DB::unprepared("CREATE TRIGGER md2_dsn_returns_no_delete BEFORE DELETE ON {$t} FOR EACH ROW BEGIN SELECT RAISE(ABORT, '".self::MSG."'); END");
        }
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->exists()) {
            throw new \RuntimeException('M-D.2: the DSN history holds rows — not dropped (proofs are never deleted by a rollback).');
        }
        foreach (['md2_dsn_returns_no_update', 'md2_dsn_returns_no_delete'] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
        Schema::dropIfExists(self::TABLE);
    }
};
