<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finalisation 2 (ADR-908) — absences : the POLICY of each Company absence type, the three INDEPENDENT dimensions of
 * each absence (nature = the type ; authorization ; justification), its supporting documents (versions, review) and its
 * history, the « arrêt de travail / AT-MP » file. ADDITIVE only : existing types and absences keep null (= the
 * historical behaviour : no justification expected, authorization from the leave status).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_leave_types', function (Blueprint $t) {
            $t->string('category', 32)->nullable()->after('name');
            $t->json('durations')->nullable();               // full | partial | multi
            $t->string('counting_unit', 16)->nullable();     // minutes | hours | days | half_days
            $t->string('justification_policy', 12)->nullable(); // required | optional | none
            $t->unsignedInteger('justification_delay_hours')->nullable();
            $t->boolean('extendable')->default(false);
            $t->json('declarable_by')->nullable();           // employee | manager | hr
            $t->json('validated_by')->nullable();            // manager | hr
            $t->string('payroll_effect', 16)->nullable();    // paid | unpaid | variable
            $t->string('template_key', 40)->nullable();
            $t->timestamp('archived_at')->nullable();
        });
        Schema::table('workforce_leave_requests', function (Blueprint $t) {
            $t->string('authorization_status', 16)->nullable();  // requested | authorized | unauthorized | to_review
            $t->string('justification_status', 16)->nullable();  // not_required | optional | expected | submitted | in_review | accepted | refused | late
            $t->timestamp('justification_due_at')->nullable();
            $t->timestamp('justification_reminded_at')->nullable();
            $t->timestamp('justification_late_at')->nullable();
            $t->unsignedBigInteger('extends_leave_request_id')->nullable();
            $t->json('stoppage')->nullable();                    // « arrêt de travail / AT-MP » administrative file (no diagnosis)
        });
        Schema::create('workforce_absence_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('leave_request_id')->constrained('workforce_leave_requests')->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('workforce_employees')->cascadeOnDelete();
            $t->string('kind', 16)->default('initial');          // initial | replacement | complement
            $t->string('path', 255);
            $t->string('name', 200);
            $t->string('mime', 80);
            $t->unsignedInteger('size');
            $t->string('engine', 40)->nullable();
            $t->string('review_status', 12)->default('submitted'); // submitted | accepted | refused
            $t->string('review_reason', 500)->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('comment', 500)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'leave_request_id'], 'wf_abs_docs_leave');
        });
        Schema::create('workforce_absence_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('leave_request_id')->constrained('workforce_leave_requests')->cascadeOnDelete();
            $t->string('event', 40);
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('actor_kind', 16)->nullable();   // employee | manager | hr | system
            $t->json('payload')->nullable();
            $t->boolean('visible_to_employee')->default(true);
            $t->timestamp('created_at')->nullable();
            $t->index(['company_id', 'leave_request_id'], 'wf_abs_events_leave');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_absence_events');
        Schema::dropIfExists('workforce_absence_documents');
        Schema::table('workforce_leave_requests', fn (Blueprint $t) => $t->dropColumn(['authorization_status', 'justification_status', 'justification_due_at', 'justification_reminded_at', 'justification_late_at', 'extends_leave_request_id', 'stoppage']));
        Schema::table('workforce_leave_types', fn (Blueprint $t) => $t->dropColumn(['category', 'durations', 'counting_unit', 'justification_policy', 'justification_delay_hours', 'extendable', 'declarable_by', 'validated_by', 'payroll_effect', 'template_key', 'archived_at']));
    }
};
