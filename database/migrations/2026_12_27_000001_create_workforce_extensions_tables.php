<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-873 (Workforce 6.0 phase 7) — expense reports, communication centre (announcements + technical read receipts,
 * never « certified »), escalation trail of pending requests. Purely additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_expenses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('workforce_employees')->cascadeOnDelete();
            $t->date('spent_on');
            $t->string('category', 30);                                // meal | transport | lodging | mileage | supplies | other
            $t->unsignedInteger('amount_cents');
            $t->char('currency', 3);
            $t->string('description', 300);
            $t->string('status', 12)->default('submitted');           // submitted | approved | rejected | cancelled
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('decided_at')->nullable();
            $t->string('decision_reason', 300)->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['company_id', 'status'], 'wf_expenses_company_status_idx');
        });

        Schema::create('workforce_announcements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('title', 150);
            $t->text('body');
            $t->string('audience', 12)->default('all');                // all | department | job_role
            $t->unsignedBigInteger('audience_id')->nullable();
            $t->boolean('ack_required')->default(false);
            $t->string('status', 12)->default('draft');                // draft | published | archived
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('published_at')->nullable();
            $t->timestamps();
        });

        Schema::create('workforce_announcement_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('announcement_id')->constrained('workforce_announcements')->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('workforce_employees')->cascadeOnDelete();
            $t->dateTime('read_at');                                  // technical acknowledgement (in-app), not a certified proof
            $t->timestamps();
            $t->unique(['announcement_id', 'employee_id'], 'wf_announce_receipt_unique');
        });

        Schema::create('workforce_request_escalations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('request_type', 20);                           // leave | timesheet | shift_swap | day_declaration | expense
            $t->unsignedBigInteger('request_id');
            $t->string('stage', 12);                                  // reminded | escalated
            $t->unsignedInteger('recipients')->default(0);
            $t->dateTime('created_at');
            $t->unique(['request_type', 'request_id', 'stage'], 'wf_req_escalation_once_unique');
        });
    }

    public function down(): void
    {
        foreach (['workforce_request_escalations', 'workforce_announcement_receipts', 'workforce_announcements', 'workforce_expenses'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
