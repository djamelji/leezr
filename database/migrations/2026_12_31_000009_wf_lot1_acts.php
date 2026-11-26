<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Workforce finalisation — Lot 1 (ADR-907) : four distinct dimensions. ADDITIVE only (nothing existing changes) :
 *  - the worker STATUS (employee / independent / contractor) on the person — null keeps the historical meaning (employee) ;
 *  - the activity tracking by ACTS on a time policy (`acts_tracking`) — the time tracking (C2.3) is unchanged ;
 *  - a catalogue of act types, their DATED rates (company / position / person) and the acts performed, with validation,
 *    contest, cancellation, rectification and duplicate reference. Remuneration types `piece` / `mixed` are values of
 *    the existing `compensation_type` string column (no schema change).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_employees', function (Blueprint $t) {
            $t->string('worker_status', 16)->nullable()->after('status');
        });
        Schema::table('workforce_time_policies', function (Blueprint $t) {
            $t->boolean('acts_tracking')->default(false)->after('mode');
        });
        Schema::create('workforce_act_types', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('key', 40);
            $t->string('name', 120);
            $t->string('unit', 40)->nullable();
            $t->string('description', 500)->nullable();
            $t->boolean('is_active')->default(true);
            $t->string('source', 24)->default('company'); // company | jobdomain_preset
            $t->timestamps();
            $t->unique(['company_id', 'key'], 'wf_act_types_key_unique');
        });
        Schema::create('workforce_act_rates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('act_type_id')->constrained('workforce_act_types')->cascadeOnDelete();
            $t->string('scope', 16); // company | job_role | employee
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->integer('amount_cents');
            $t->string('currency', 3);
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->string('reason', 500)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'act_type_id', 'scope', 'scope_id'], 'wf_act_rates_lookup');
        });
        Schema::create('workforce_act_records', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('workforce_employees')->cascadeOnDelete();
            $t->foreignId('act_type_id')->constrained('workforce_act_types');
            $t->date('date');
            $t->decimal('quantity', 10, 2);
            $t->integer('unit_amount_cents')->nullable(); // snapshot of the dated rate ; null = no rate (cannot be approved)
            $t->string('currency', 3)->nullable();
            $t->integer('total_cents')->nullable();
            $t->unsignedBigInteger('rate_id')->nullable();
            $t->string('status', 16)->default('declared'); // declared | approved | contested | rejected | cancelled | rectified
            $t->string('reference', 80)->nullable(); // external reference (delivery number, ticket…) : duplicate guard
            $t->string('note', 500)->nullable();
            $t->foreignId('declared_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_reason', 500)->nullable();
            $t->unsignedBigInteger('corrects_id')->nullable(); // rectification of an earlier record
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['company_id', 'employee_id', 'date'], 'wf_act_records_emp_date');
            $t->unique(['company_id', 'employee_id', 'act_type_id', 'reference'], 'wf_act_records_ref_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_act_records');
        Schema::dropIfExists('workforce_act_rates');
        Schema::dropIfExists('workforce_act_types');
        Schema::table('workforce_time_policies', fn (Blueprint $t) => $t->dropColumn('acts_tracking'));
        Schema::table('workforce_employees', fn (Blueprint $t) => $t->dropColumn('worker_status'));
    }
};
