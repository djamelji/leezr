<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-903 (P0 présence B) — presence incidents, persisted and auditable. Additive and reversible : no existing table is
 * rewritten, no historical record is reinterpreted (detection starts at the activation date of each company).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_presence_incidents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->unsignedBigInteger('employee_id')->index();
            $t->unsignedBigInteger('shift_id')->nullable()->index(); // no FK : a cancelled / changed shift never erases the incident
            $t->unsignedBigInteger('time_entry_id')->nullable();
            $t->unsignedBigInteger('leave_request_id')->nullable();
            $t->date('local_date');
            $t->string('dedupe_key', 96);
            $t->string('type', 32);              // nature (fact) : not_arrived, presumed_absence, late_arrival, …
            $t->string('status', 32);            // treatment : detected, awaiting_justification, awaiting_decision, regularised, confirmed, dismissed
            $t->string('qualification', 40)->nullable(); // final : justified_absence, unjustified_absence, forgotten_punch, …
            $t->string('severity', 10)->default('info');
            $t->integer('minutes')->nullable();
            $t->dateTime('expected_start')->nullable(); // wall clock of `timezone` (snapshot of the shift when detected / last seen)
            $t->dateTime('expected_end')->nullable();
            $t->string('timezone', 64)->nullable();
            $t->timestamp('expected_at')->nullable();   // instants (UTC)
            $t->timestamp('observed_at')->nullable();
            $t->boolean('fact_active')->default(true);
            $t->boolean('blocks_timesheet')->default(false);
            $t->json('policy_snapshot')->nullable();
            $t->timestamp('detected_at');
            $t->timestamp('last_evaluated_at')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->unsignedBigInteger('responsible_user_id')->nullable();
            $t->string('justification_kind', 32)->nullable();
            $t->text('justification')->nullable();
            $t->dateTime('proposed_clock_in')->nullable();  // instants proposed by the employee for a forgotten punch
            $t->dateTime('proposed_clock_out')->nullable();
            $t->unsignedBigInteger('justified_by_user_id')->nullable();
            $t->timestamp('justified_at')->nullable();
            $t->text('decision_reason')->nullable();
            $t->unsignedBigInteger('decided_by_user_id')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('employee_reminded_at')->nullable();
            $t->timestamp('manager_alerted_at')->nullable();
            $t->timestamp('absence_alerted_at')->nullable();
            $t->timestamp('escalated_at')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->unique(['company_id', 'dedupe_key'], 'wpi_company_dedupe_unique');
            $t->index(['company_id', 'local_date'], 'wpi_company_date');
            $t->index(['company_id', 'status'], 'wpi_company_status');
        });

        Schema::create('workforce_presence_incident_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->unsignedBigInteger('incident_id')->index();
            $t->string('event', 40);
            $t->string('from_status', 32)->nullable();
            $t->string('to_status', 32)->nullable();
            $t->string('from_type', 32)->nullable();
            $t->string('to_type', 32)->nullable();
            $t->string('actor_kind', 12); // system | employee | manager
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('workforce_presence_detection_states', function (Blueprint $t) {
            $t->foreignId('company_id')->primary()->constrained('companies')->cascadeOnDelete();
            $t->date('since');                    // first day detected (no incident is ever created before it)
            $t->timestamp('last_run_at')->nullable();
            $t->date('last_day_done')->nullable();
            $t->timestamps();
        });

        Schema::table('workforce_time_policies', function (Blueprint $t) {
            $t->json('presence_rules')->nullable()->after('correction_delay_days'); // null key = inherit (PresenceRules)
        });
    }

    public function down(): void
    {
        Schema::table('workforce_time_policies', fn (Blueprint $t) => $t->dropColumn('presence_rules'));
        Schema::dropIfExists('workforce_presence_detection_states');
        Schema::dropIfExists('workforce_presence_incident_events');
        Schema::dropIfExists('workforce_presence_incidents');
    }
};
