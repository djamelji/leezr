<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C2.3 (ADR-907) — individual work tracking modes. ADDITIVE only : no existing row is rewritten.
 *  - a time policy can be assigned per contract regime (scope `work_model`, key = the regime) ;
 *  - a mode B declaration carries the declared hours on an hourly contract (start, end, break, minutes), its counting
 *    and who declared it when it is not the employee ;
 *  - a timesheet line / period knows how the day was tracked and its day fraction (days counting, never hours) ;
 *  - periodic workload reviews of an employee tracked in days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_time_policy_assignments', function (Blueprint $t) {
            $t->string('scope_key', 40)->nullable()->after('scope_id');
        });
        Schema::table('workforce_day_declarations', function (Blueprint $t) {
            $t->time('start_time')->nullable()->after('kind');
            $t->time('end_time')->nullable()->after('start_time');
            $t->unsignedSmallInteger('break_minutes')->nullable()->after('end_time');
            $t->unsignedInteger('worked_minutes')->nullable()->after('break_minutes');
            $t->string('counting', 8)->nullable()->after('worked_minutes');
            $t->foreignId('declared_by')->nullable()->after('policy_id')->constrained('users')->nullOnDelete();
        });
        Schema::table('workforce_timesheet_lines', function (Blueprint $t) {
            $t->string('tracking_mode', 12)->nullable();
            $t->decimal('day_fraction', 3, 2)->nullable();
        });
        Schema::table('workforce_timesheet_periods', function (Blueprint $t) {
            $t->string('counting', 8)->nullable();
            $t->decimal('total_worked_days', 6, 2)->nullable();
        });
        Schema::create('workforce_workload_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('workforce_employees')->cascadeOnDelete();
            $t->date('review_date');
            $t->date('period_from')->nullable();
            $t->date('period_to')->nullable();
            $t->string('workload', 12);                 // adapted | heavy | excessive
            $t->boolean('rest_respected');
            $t->boolean('balance_ok');
            $t->string('notes', 1000)->nullable();
            $t->string('actions', 1000)->nullable();
            $t->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'employee_id', 'review_date'], 'wf_workload_reviews_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_workload_reviews');
        Schema::table('workforce_timesheet_periods', fn (Blueprint $t) => $t->dropColumn(['counting', 'total_worked_days']));
        Schema::table('workforce_timesheet_lines', fn (Blueprint $t) => $t->dropColumn(['tracking_mode', 'day_fraction']));
        Schema::table('workforce_day_declarations', function (Blueprint $t) {
            $t->dropConstrainedForeignId('declared_by');
            $t->dropColumn(['start_time', 'end_time', 'break_minutes', 'worked_minutes', 'counting']);
        });
        Schema::table('workforce_time_policy_assignments', fn (Blueprint $t) => $t->dropColumn('scope_key'));
    }
};
