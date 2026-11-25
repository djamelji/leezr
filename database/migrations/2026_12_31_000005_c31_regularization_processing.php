<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C3.1 (ADR-907, I6) — processing of a regularisation by payroll preparation, ADDITIVE : a status (to_process →
 * included in ONE later payroll period as a distinct adjustment | dismissed with a reason), the period it is attached
 * to and who / when / why. The locked timesheet of the corrected day is never touched ; no amount is computed here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_time_regularizations', function (Blueprint $t) {
            $t->string('status', 20)->default('to_process')->after('booked_on');
            $t->foreignId('payroll_run_id')->nullable()->after('status')->constrained('workforce_payroll_runs')->nullOnDelete();
            $t->foreignId('processed_by')->nullable()->after('payroll_run_id')->constrained('users')->nullOnDelete();
            $t->timestamp('processed_at')->nullable()->after('processed_by');
            $t->string('processing_note', 500)->nullable()->after('processed_at');
            $t->index(['company_id', 'status'], 'wf_time_reg_company_status');
        });
    }

    public function down(): void
    {
        Schema::table('workforce_time_regularizations', function (Blueprint $t) {
            $t->dropIndex('wf_time_reg_company_status');
            $t->dropConstrainedForeignId('payroll_run_id');
            $t->dropConstrainedForeignId('processed_by');
            $t->dropColumn(['status', 'processed_at', 'processing_note']);
        });
    }
};
