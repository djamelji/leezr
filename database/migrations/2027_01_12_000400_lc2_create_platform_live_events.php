<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LC-2 (ADR-967.10) — the Platform live journal (DM-0 §3.6) : a DIFFUSION journal, never a source of truth.
 * A row is written PENDING inside the business transaction (transactional capture : a rolled back change leaves
 * nothing) ; after commit a short locked transaction gives it its global `seq` (safe visibility order), then it is
 * dispatched. `dedup_key` is unique : the same business fact is never journaled twice. The payload is minimal and
 * carries no personal data ; reading it goes through the authorised API (permission or device capability).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_live_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('seq')->nullable()->unique();   // given after commit, under the sequence lock
            $table->string('type', 60);
            $table->string('priority', 12);                             // info | success | celebration | warning | critical
            $table->string('dedup_key', 160)->unique();
            $table->string('required_permission', 60)->nullable();      // who may read it on the Platform side
            $table->json('metric_keys')->nullable();                    // invalidated metrics ; a device reads it if granted one
            $table->json('payload')->nullable();
            $table->timestamp('occurred_at', 3);                        // ms : end-to-end latency is measured from it
            $table->timestamp('sequenced_at', 3)->nullable();
            $table->timestamp('dispatched_at', 3)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['seq', 'occurred_at']);
            $table->index('dispatched_at');
        });

        Schema::create('platform_live_sequence', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();               // a single row
            $table->unsignedBigInteger('last_seq')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_live_sequence');
        Schema::dropIfExists('platform_live_events');
    }
};
