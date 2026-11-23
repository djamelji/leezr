<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-868 (Workforce 6.0 phase 2) — the living core: transactional outbox of domain events with a per-company
 * monotonic sequence, idempotent consumers, and optimistic versions on the first collaborative aggregates.
 * Additive and reversible: existing rows only receive `lock_version = 0`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('seq');                 // monotonic per company (gap detection, ordering)
            $table->string('type', 80);                        // e.g. shift.updated, leave.approved, time.clocked_in
            $table->string('resource_type', 40)->nullable();
            $table->string('resource_id', 64)->nullable();
            $table->unsignedInteger('version')->nullable();    // aggregate version after the write
            $table->string('origin', 80)->default('system');   // user:{id} | connection:{id} | ai:{req} | api_client:{id} | system
            $table->json('audience');                          // who may know: {"all":true} | {"permission":…} | {"users":[…]}
            $table->json('payload')->nullable();               // minimal, never personal data
            $table->timestamp('occurred_at');
            $table->timestamp('dispatched_at')->nullable();
            $table->unique(['company_id', 'seq'], 'domain_events_company_seq');
            $table->index(['company_id', 'occurred_at'], 'domain_events_company_time');
            $table->index(['dispatched_at'], 'domain_events_pending');
        });

        Schema::create('company_event_sequences', function (Blueprint $table) {
            $table->foreignId('company_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_seq')->default(0);
        });

        Schema::create('event_consumptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_event_id')->constrained('domain_events')->cascadeOnDelete();
            $table->string('consumer', 60);
            $table->timestamp('processed_at');
            $table->unique(['domain_event_id', 'consumer'], 'event_consumptions_once');
        });

        foreach (['workforce_shifts', 'workforce_leave_requests', 'workforce_employees'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->unsignedInteger('lock_version')->default(0);
            });
        }
    }

    public function down(): void
    {
        foreach (['workforce_shifts', 'workforce_leave_requests', 'workforce_employees'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->dropColumn('lock_version'));
        }
        Schema::dropIfExists('event_consumptions');
        Schema::dropIfExists('company_event_sequences');
        Schema::dropIfExists('domain_events');
    }
};
