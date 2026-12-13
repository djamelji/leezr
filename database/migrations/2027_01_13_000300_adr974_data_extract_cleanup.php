<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-974.6 (P1c-5.7) — secure cleanup of the Data Extract artefacts :
 *  - company_data_export_volumes.released_at : the volume's file was released (deleted, then uncounted by TenantStorage) ;
 *    the row stays as the trace of what was published ;
 *  - data_extract_cleanup_issues : what the cleanup could not do (failed : an allowed operation that really failed ;
 *    unsafe : ownership or safety not demonstrated — kept), with a capped progressive retry delay and the moment it was
 *    reported ; resolved once cleaned. No personal data (paths are technical : company / export / attempt identifiers) ;
 *  - data_extract_cleanup_cursors : the persistent position of each bounded physical sweep (resumed after an interruption).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_data_export_volumes', function (Blueprint $table) {
            $table->timestamp('released_at')->nullable();
            $table->index('released_at', 'cdev_released_idx');
        });
        Schema::create('data_extract_cleanup_issues', function (Blueprint $table) {
            $table->id();
            $table->string('source', 4); // s1 | s2 | s3 | s4
            $table->string('subject', 255); // the relative path, or volume:{id}
            $table->char('subject_hash', 64)->unique();
            $table->foreignId('company_id')->nullable()->index(); // no FK : the company may be gone (orphans are what this tracks)
            $table->unsignedBigInteger('export_id')->nullable()->index();
            $table->string('state', 10); // failed | unsafe
            $table->string('reason', 40);
            $table->unsignedInteger('failures')->default(0);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('reported_at')->nullable();
            // an operator acknowledged THIS finding (subject, state, reason) : it stops failing the task — never a permission
            // to delete ; a different finding on the same subject clears it and is reported again
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->index(['resolved_at', 'state'], 'deci_open_idx');
        });
        Schema::create('data_extract_cleanup_cursors', function (Blueprint $table) {
            $table->string('name', 20)->primary(); // s3 | s4
            $table->string('position', 255)->nullable();
            $table->unsignedInteger('cycle')->default(0);
            $table->timestamp('cycle_started_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_extract_cleanup_cursors');
        Schema::dropIfExists('data_extract_cleanup_issues');
        Schema::table('company_data_export_volumes', function (Blueprint $table) {
            $table->dropIndex('cdev_released_idx');
            $table->dropColumn('released_at');
        });
    }
};
