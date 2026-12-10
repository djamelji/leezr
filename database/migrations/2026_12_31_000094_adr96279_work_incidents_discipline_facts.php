<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-962.79 (D4) — professional incidents and the disciplinary facts registry. Additive and reversible ; NO backfill :
 * the registry only receives facts established from now on (never a retroactive eligibility, ADR-962.78 rev. 3 C1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_work_incidents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->unsignedBigInteger('employee_id');
            $t->string('category', 32);                 // customer, safety, equipment, conduct, instruction, other
            $t->date('occurred_on');                    // date of the facts
            $t->date('known_on');                       // date the employer learnt of them (entered, never the creation date)
            $t->string('title', 160);
            $t->text('description');                    // internal (reviewers)
            $t->text('employee_summary');               // what the employee is told (no third party, no confidential element)
            $t->json('witnesses')->nullable();          // confidential : never shown to the employee
            $t->string('status', 24);                   // declared, established, no_action, cancelled
            $t->unsignedBigInteger('declared_by_user_id');
            $t->unsignedBigInteger('qualified_by_user_id')->nullable();
            $t->timestamp('qualified_at')->nullable();
            $t->text('qualification_reason')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['company_id', 'employee_id'], 'wwi_company_employee');
            $t->index(['company_id', 'status'], 'wwi_company_status');
        });

        Schema::create('workforce_work_incident_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('incident_id')->index();
            $t->string('event', 40);
            $t->string('actor_kind', 16);               // declarer, reviewer, employee, system
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('created_at');
        });

        Schema::create('workforce_work_incident_documents', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('incident_id')->index();
            $t->string('side', 10);                     // employer, employee
            $t->boolean('communicable')->default(false); // an employer piece the employee may read
            $t->string('path');
            $t->string('name', 200);
            $t->string('mime', 120)->nullable();
            $t->unsignedInteger('size');
            $t->string('scan_engine', 40)->nullable();
            $t->unsignedBigInteger('uploaded_by_user_id');
            $t->timestamps();
        });

        Schema::create('workforce_discipline_facts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->unsignedBigInteger('employee_id');
            $t->string('source_type', 24);              // presence_incident, work_incident
            $t->unsignedBigInteger('source_id');
            $t->string('nature', 64);                   // e.g. presence.late_arrival.unjustified, work_incident.safety
            $t->date('occurred_on');
            $t->date('known_on');
            $t->string('known_on_origin', 16);          // declared, detection, corrected
            $t->string('state', 16)->default('eligible'); // eligible, reserved, sanctioned, time_barred, invalidated, dismissed
            $t->text('state_reason')->nullable();
            $t->timestamp('state_changed_at')->nullable();
            $t->unsignedBigInteger('state_changed_by')->nullable();
            $t->unsignedBigInteger('procedure_id')->nullable(); // D5
            $t->unsignedBigInteger('sanction_id')->nullable();  // D5
            // contestation : an independent dimension (never a state) — rev. 3 C2
            $t->string('contest_status', 10)->default('none'); // none, open, upheld, rejected
            $t->timestamp('contested_at')->nullable();
            $t->unsignedBigInteger('contested_by')->nullable();
            $t->text('contest_reason')->nullable();
            $t->text('contest_resolution')->nullable();
            $t->timestamp('contest_resolved_at')->nullable();
            $t->unsignedBigInteger('contest_resolved_by')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->unique(['company_id', 'source_type', 'source_id'], 'wdf_company_source_unique');
            $t->index(['company_id', 'employee_id', 'state'], 'wdf_company_employee_state');
        });

        Schema::create('workforce_discipline_fact_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('fact_id')->index();
            $t->string('event', 40);
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_discipline_fact_events');
        Schema::dropIfExists('workforce_discipline_facts');
        Schema::dropIfExists('workforce_work_incident_documents');
        Schema::dropIfExists('workforce_work_incident_events');
        Schema::dropIfExists('workforce_work_incidents');
    }
};
