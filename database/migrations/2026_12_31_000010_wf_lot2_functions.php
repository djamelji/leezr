<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Workforce finalisation — Lot 2 (ADR-907) : COMPLEMENTARY functions of one person (the main position on the contract is
 * kept), dated, permanent or temporary, suspendable, with an optional allowance and references to the amendment /
 * document that formalise them (never required) ; and the function EXERCISED during a shift. ADDITIVE only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_employee_functions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('workforce_employees')->cascadeOnDelete();
            $t->foreignId('job_role_id')->constrained('workforce_job_roles');
            $t->string('status', 16)->default('active'); // active | suspended | ended
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->boolean('permanent')->default(true);
            $t->integer('allowance_cents')->nullable();
            $t->string('currency', 3)->nullable();
            $t->unsignedBigInteger('amendment_id')->nullable();
            $t->unsignedBigInteger('document_id')->nullable();
            $t->string('reason', 500)->nullable();
            $t->json('history')->nullable(); // dated actions : added / suspended / resumed / ended (who, when, why)
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['company_id', 'employee_id'], 'wf_emp_functions_emp');
        });
        Schema::table('workforce_shifts', function (Blueprint $t) {
            $t->unsignedBigInteger('job_role_id')->nullable()->after('work_location_id'); // the function exercised
        });
    }

    public function down(): void
    {
        Schema::table('workforce_shifts', fn (Blueprint $t) => $t->dropColumn('job_role_id'));
        Schema::dropIfExists('workforce_employee_functions');
    }
};
