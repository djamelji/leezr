<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-962.68 (P1) — the Company's minimal notice to FILE a request of this type, in calendar days (0 = none, the
 * historical behaviour). A management preference : never presented as a legal delay (the employer's own delays on
 * the order of departures / changes of dates are another subject, not handled here).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('workforce_leave_types', 'min_notice_days')) {
            Schema::table('workforce_leave_types', function (Blueprint $table) {
                $table->unsignedSmallInteger('min_notice_days')->default(0)->after('justification_delay_hours');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('workforce_leave_types', 'min_notice_days')) {
            Schema::table('workforce_leave_types', fn (Blueprint $table) => $table->dropColumn('min_notice_days'));
        }
    }
};
