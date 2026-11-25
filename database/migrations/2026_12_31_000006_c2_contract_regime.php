<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C2 (ADR-907) — contract regime, classification and establishment : one canonical column each, all nullable
 * (existing contracts keep their signed terms ; empty values are PROPOSED to HR, never imposed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_employment_contracts', function (Blueprint $t) {
            $t->string('time_basis', 16)->nullable()->after('weekly_hours'); // full_time | part_time (hourly model only)
            $t->unsignedSmallInteger('forfait_days')->nullable()->after('time_basis'); // days package : annual cap
            $t->string('professional_category', 64)->nullable()->after('forfait_days'); // free, « unverified » (D01)
            $t->string('classification_coefficient', 32)->nullable()->after('professional_category');
            $t->foreignId('establishment_id')->nullable()->after('convention_collective_id')
                ->constrained('workforce_establishments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('workforce_employment_contracts', function (Blueprint $t) {
            $t->dropConstrainedForeignId('establishment_id');
            $t->dropColumn(['time_basis', 'forfait_days', 'professional_category', 'classification_coefficient']);
        });
    }
};
