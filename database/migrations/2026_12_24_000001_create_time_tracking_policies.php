<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-870 (Workforce 6.0 phase 4) — time-tracking policies (modes A/B/C) resolved employee > position > Company >
 * Market, proportionate geolocation (punctual positions, purged), daily declarations (mode B), site QR secrets.
 * Purely additive: no existing column changed, no data rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_time_policies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name', 100);
            $t->boolean('is_default')->default(false);
            $t->char('mode', 1)->default('A');                       // A clock · B daily · C no individual clocking
            $t->string('substitution', 40)->nullable();              // mode C mechanism (a Market-accepted key)
            $t->boolean('half_day_allowed')->default(true);          // mode B
            $t->string('validation', 12)->default('manager');        // auto | manager | hr
            $t->json('channels')->nullable();                        // web, mobile, qr, kiosk, whatsapp, telegram
            $t->string('geolocation', 12)->default('off');           // off | conditional | required
            $t->text('geo_justification')->nullable();
            $t->unsignedInteger('geo_radius_m')->default(200);
            $t->unsignedSmallInteger('correction_delay_days')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->unique(['company_id', 'name'], 'wf_time_policies_company_name_unique');
        });

        Schema::create('workforce_time_policy_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('scope', 12);                                 // company | job_role | employee
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->foreignId('policy_id')->constrained('workforce_time_policies')->cascadeOnDelete();
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->string('reason', 300)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'scope', 'scope_id', 'effective_from'], 'wf_time_assign_lookup_idx');
        });

        Schema::create('workforce_time_entry_positions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('time_entry_id')->constrained('workforce_time_entries')->cascadeOnDelete();
            $t->string('event', 12);                                 // clock_in | clock_out
            $t->decimal('latitude', 8, 4)->nullable();               // rounded (~11 m): zone control only
            $t->decimal('longitude', 8, 4)->nullable();
            $t->unsignedInteger('accuracy_m')->nullable();
            $t->string('zone_status', 14);                           // in_zone | out_of_zone | site_verified | no_position | low_accuracy | unknown_zone
            $t->foreignId('work_location_id')->nullable()->constrained('workforce_work_locations')->nullOnDelete();
            $t->dateTime('device_at')->nullable();
            $t->dateTime('received_at');
            $t->date('purge_after');
            $t->timestamps();
            $t->index(['company_id', 'purge_after'], 'wf_time_positions_purge_idx');
        });

        Schema::create('workforce_day_declarations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('workforce_employees')->cascadeOnDelete();
            $t->date('date');
            $t->string('kind', 12);                                  // worked | half_am | half_pm | rest | absence
            $t->string('note', 300)->nullable();
            $t->string('status', 12)->default('declared');           // declared | approved | rejected
            $t->foreignId('policy_id')->nullable()->constrained('workforce_time_policies')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('decided_at')->nullable();
            $t->string('decision_reason', 300)->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->unique(['employee_id', 'date'], 'wf_day_decl_employee_date_unique');
        });

        Schema::table('workforce_work_locations', function (Blueprint $t) {
            $t->decimal('latitude', 8, 4)->nullable();
            $t->decimal('longitude', 8, 4)->nullable();
            $t->unsignedInteger('geo_radius_m')->nullable();
            $t->string('qr_secret', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workforce_work_locations', function (Blueprint $t) {
            $t->dropColumn(['latitude', 'longitude', 'geo_radius_m', 'qr_secret']);
        });
        Schema::dropIfExists('workforce_day_declarations');
        Schema::dropIfExists('workforce_time_entry_positions');
        Schema::dropIfExists('workforce_time_policy_assignments');
        Schema::dropIfExists('workforce_time_policies');
    }
};
