<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Workforce finalisation — Lot 4 (ADR-907) : the CONTRACTUAL reference period of a package (days : the start of the
 * yearly period, « MM-DD » ; hours : volume and period). Contract data entered by HR from the package agreement —
 * never a legal value ; amendable (dated) like the other terms. ADDITIVE only : existing contracts keep null (= not
 * recorded, the counter says so and computes no balance).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_employment_contracts', function (Blueprint $t) {
            $t->string('forfait_reference_start', 5)->nullable()->after('forfait_days');
            $t->decimal('forfait_hours_volume', 7, 2)->nullable()->after('forfait_reference_start');
            $t->string('forfait_hours_period', 8)->nullable()->after('forfait_hours_volume'); // week | month | year
        });
    }

    public function down(): void
    {
        Schema::table('workforce_employment_contracts', fn (Blueprint $t) => $t->dropColumn(['forfait_reference_start', 'forfait_hours_volume', 'forfait_hours_period']));
    }
};
