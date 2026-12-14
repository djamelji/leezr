<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M-D.2 (2026-12-14) — the DPAE (déclaration préalable à l'embauche) as a MANUAL formality of the hiring file : the Company
 * declares on the organisation's own service, then records here the date, the organisation's reference and its proof.
 * Leezr transmits nothing. APPEND-ONLY (enforced in the database) : a correction is a new row, the former one stays.
 * Additive, no existing row modified.
 */
return new class extends Migration
{
    private const TABLE = 'workforce_dpae_records';

    private const MSG = 'M-D.2: the DPAE records of a hiring are append-only';

    public function up(): void
    {
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('workforce_employees')->restrictOnDelete();
            $table->unsignedBigInteger('onboarding_invitation_id')->nullable(); // the hiring file it was recorded from
            $table->date('declared_on');                 // the day the Company declared, as it states it
            $table->string('reference', 120)->nullable(); // the organisation's acknowledgement number
            $table->string('proof_path');
            $table->text('note')->nullable();             // required for a correction
            $table->unsignedBigInteger('corrects_id')->nullable();
            $table->unsignedBigInteger('actor_id');
            $table->timestamp('created_at')->nullable();
            $table->index(['company_id', 'employee_id', 'id']);
        });

        $t = self::TABLE;
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER md2_dpae_no_update BEFORE UPDATE ON {$t} FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MSG."'; END");
            DB::unprepared("CREATE TRIGGER md2_dpae_no_delete BEFORE DELETE ON {$t} FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MSG."'; END");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER md2_dpae_no_update BEFORE UPDATE ON {$t} FOR EACH ROW BEGIN SELECT RAISE(ABORT, '".self::MSG."'); END");
            DB::unprepared("CREATE TRIGGER md2_dpae_no_delete BEFORE DELETE ON {$t} FOR EACH ROW BEGIN SELECT RAISE(ABORT, '".self::MSG."'); END");
        }
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->exists()) {
            throw new \RuntimeException('M-D.2: DPAE records exist — not dropped (proofs are never deleted by a rollback).');
        }
        foreach (['md2_dpae_no_update', 'md2_dpae_no_delete'] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
        Schema::dropIfExists(self::TABLE);
    }
};
