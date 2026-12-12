<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-965.3 — a month of paid-leave accrual NOT recorded while the leave module was off. It is noted « pending » (never a
 * credit), so current accruals go on ; HR then decides it : credited (computed by the contracts of that month, into the
 * ledger) or acknowledged without credit (already handled outside Leezr), with a mandatory reason. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('leave_accrual_regularisations')) {
            return;
        }
        Schema::create('leave_accrual_regularisations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('period_key', 7); // YYYY-MM
            $table->string('status', 20)->default('pending'); // pending | credited | acknowledged
            $table->text('reason')->nullable();
            $table->unsignedInteger('employees_credited')->default(0);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'period_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_accrual_regularisations');
    }
};
