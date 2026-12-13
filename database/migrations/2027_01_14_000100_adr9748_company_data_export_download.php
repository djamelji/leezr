<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-974.8 (P1c-5.9) — secure download of an extraction. Additive only :
 *  - one-time download tickets (only the SHA-256 of the token is stored ; bound to user, session, company, export,
 *    published attempt and volume ; 60 s ; consumed atomically) ;
 *  - the active download streams (bounded per export, per company and in total ; a stream refreshes its row while it
 *    runs, a row no longer refreshed is the trace of a dead process and is reclaimed), and the single row every
 *    admission locks so the limits can never be exceeded by two concurrent admissions ;
 *  - the observed integrity of a published volume (never deleted, never repaired : recorded).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_data_export_download_tickets', function (Blueprint $t) {
            $t->id();
            $t->char('token_hash', 64)->unique();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            // MySQL caps identifiers at 64 characters : the generated name would not fit
            $t->foreignId('company_data_export_id')->constrained(indexName: 'cde_download_tickets_export_fk')->cascadeOnDelete();
            $t->unsignedInteger('attempt');
            $t->string('volume', 8);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->char('session_hash', 64);
            $t->timestamp('expires_at')->index();
            $t->timestamp('consumed_at')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('company_data_export_streams', function (Blueprint $t) {
            $t->id();
            $t->char('token', 32)->unique();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('company_data_export_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->timestamp('started_at');
            $t->timestamp('heartbeat_at')->index();
        });

        Schema::create('company_data_export_stream_gate', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
        });
        DB::table('company_data_export_stream_gate')->insert(['id' => 1]);

        Schema::table('company_data_export_volumes', function (Blueprint $t) {
            $t->timestamp('integrity_failed_at')->nullable();
            $t->string('integrity_reason', 40)->nullable();
        });

        // P2 contract : « waiting for the generation lock » is shown only with its proof — set by the fenced rotation of a
        // deferral, cleared by the claim (never a guess)
        Schema::table('company_data_exports', function (Blueprint $t) {
            $t->timestamp('lock_deferred_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('company_data_exports', function (Blueprint $t) {
            $t->dropColumn('lock_deferred_at');
        });
        Schema::table('company_data_export_volumes', function (Blueprint $t) {
            $t->dropColumn(['integrity_failed_at', 'integrity_reason']);
        });
        Schema::dropIfExists('company_data_export_stream_gate');
        Schema::dropIfExists('company_data_export_streams');
        Schema::dropIfExists('company_data_export_download_tickets');
    }
};
