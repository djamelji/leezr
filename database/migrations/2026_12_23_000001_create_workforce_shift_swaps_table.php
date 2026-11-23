<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-869 (Workforce 6.0 phase 3) — employee-initiated shift swaps / give-aways. Additive and reversible.
 * Application reuses the published-shift replacement engine (CreateReplacementShiftUseCase): the original published
 * shifts are never edited nor deleted, every invariant (contract, leave, double booking, rules) is re-validated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_shift_swaps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('type', 10);                                  // give (cession) | swap (échange)
            $table->foreignId('shift_id')->constrained('workforce_shifts')->cascadeOnDelete();
            $table->unsignedInteger('shift_version');                    // version seen when proposing
            $table->foreignId('requester_employee_id')->constrained('workforce_employees')->cascadeOnDelete();
            $table->foreignId('target_employee_id')->constrained('workforce_employees')->cascadeOnDelete();
            $table->foreignId('target_shift_id')->nullable()->constrained('workforce_shifts')->cascadeOnDelete();
            $table->unsignedInteger('target_shift_version')->nullable();
            $table->string('status', 20)->default('proposed');           // proposed, accepted, applied, declined, rejected, cancelled, needs_review
            $table->string('message', 300)->nullable();
            $table->string('decision_reason', 300)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->unsignedInteger('lock_version')->default(0);
            $table->timestamps();
            $table->index(['company_id', 'status'], 'wf_swaps_company_status');
            $table->index(['shift_id', 'status'], 'wf_swaps_shift_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_shift_swaps');
    }
};
