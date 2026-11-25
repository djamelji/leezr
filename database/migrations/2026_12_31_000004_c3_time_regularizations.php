<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C3 (ADR-907, invariant I6) — a validated day never changes : a correction made after validation is a dated
 * REGULARISATION (what, from–to, signed minutes, reason, author), booked on the day it is recorded and shown on the
 * corrected day. Nothing else is rewritten (time entries, timesheet lines, leaves). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_time_regularizations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('workforce_employees')->cascadeOnDelete();
            $t->date('local_date');                                      // the corrected day
            $t->foreignId('timesheet_period_id')->nullable()->constrained('workforce_timesheet_periods')->nullOnDelete();
            $t->string('kind', 32);                                      // worked_added | worked_removed
            $t->timestamp('from_at')->nullable();
            $t->timestamp('to_at')->nullable();
            $t->string('timezone', 64)->nullable();
            $t->integer('minutes');                                      // signed
            $t->string('reason', 500);
            $t->date('booked_on');                                       // the day the regularisation is recorded
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'employee_id', 'local_date'], 'wf_time_reg_company_employee_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_time_regularizations');
    }
};
