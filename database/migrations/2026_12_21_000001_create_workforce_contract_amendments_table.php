<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-867 (Workforce 6.0 phase 1) — contract amendments (avenants), the only new HR object of the phase.
 * Additive and reversible: no existing row is read or written.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_contract_amendments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained('workforce_employment_contracts')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('workforce_employees')->cascadeOnDelete();
            $table->string('type', 30);             // compensation, working_time, position, classification, work_location, conditions, dates, mixed
            $table->date('effective_date');
            $table->string('status', 20)->default('draft'); // draft, to_sign, signed, effective, cancelled
            $table->json('changes');                // [{field, before, after}] — `before` frozen at creation, rechecked at signature
            $table->string('reason', 500)->nullable();
            $table->string('signature_mode', 20)->nullable(); // electronic (signature request) | recorded (paper, HR attestation)
            $table->unsignedBigInteger('signature_request_id')->nullable();
            $table->unsignedBigInteger('document_id')->nullable();
            $table->unsignedInteger('lock_version')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status'], 'wf_amendments_company_status');
            $table->index(['contract_id', 'status', 'effective_date'], 'wf_amendments_contract_status_date'); // explicit: MySQL 64-char limit
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_contract_amendments');
    }
};
