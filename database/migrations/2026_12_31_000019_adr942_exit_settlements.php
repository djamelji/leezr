<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-942 (ADR-937 P2-B) — the end-of-contract settlement of a departure : one per departure (company, employee, exit
 * date), its items with their state (computed / to_check / not_computable / validated / in_payroll), origin, justification,
 * framed manual inputs with history, validation and the ONE payroll period they are transmitted to (never two).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workforce_exit_settlements')) {
            Schema::create('workforce_exit_settlements', function (Blueprint $t) {
                $t->id();
                $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
                $t->unsignedBigInteger('employee_id');
                $t->date('termination_date');
                $t->string('end_kind', 40);
                $t->json('inputs')->nullable(); // framed manual inputs (reference pay…), each with reason + author + date
                $t->string('inputs_fingerprint', 64)->nullable();
                $t->timestamp('computed_at')->nullable();
                $t->unsignedBigInteger('computed_by')->nullable();
                $t->timestamps();
                $t->unique(['company_id', 'employee_id', 'termination_date'], 'wf_exit_settlement_unique');
                $t->index(['company_id', 'employee_id']);
            });
        }
        if (! Schema::hasTable('workforce_exit_settlement_items')) {
            Schema::create('workforce_exit_settlement_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
                $t->unsignedBigInteger('settlement_id');
                $t->string('item_key', 60);
                $t->bigInteger('gross_cents')->nullable();
                $t->string('state', 20); // computed | to_check | not_computable | validated | in_payroll | not_due
                $t->json('origin')->nullable();
                $t->json('justification')->nullable();
                $t->json('missing')->nullable();
                $t->string('inputs_fingerprint', 64)->nullable();
                $t->unsignedBigInteger('validated_by')->nullable();
                $t->timestamp('validated_at')->nullable();
                $t->unsignedBigInteger('payroll_run_id')->nullable();
                $t->timestamp('transmitted_at')->nullable();
                $t->unsignedBigInteger('transmitted_by')->nullable();
                $t->timestamp('exported_at')->nullable();
                $t->json('history')->nullable();
                $t->timestamps();
                $t->unique(['settlement_id', 'item_key'], 'wf_exit_item_unique');
                $t->index(['company_id', 'payroll_run_id'], 'wf_exit_item_run');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_exit_settlement_items');
        Schema::dropIfExists('workforce_exit_settlements');
    }
};
