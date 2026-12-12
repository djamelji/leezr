<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-965.3 (réserve ChatGPT) — the people HR excluded from a credited month (already regularised outside Leezr) : kept
 * with the decision, so a collective credit never needs manual corrections afterwards. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('leave_accrual_regularisations', 'excluded_employee_ids')) {
            return;
        }
        Schema::table('leave_accrual_regularisations', function (Blueprint $table) {
            $table->json('excluded_employee_ids')->nullable()->after('employees_credited');
        });
    }

    public function down(): void
    {
        Schema::table('leave_accrual_regularisations', function (Blueprint $table) {
            $table->dropColumn('excluded_employee_ids');
        });
    }
};
