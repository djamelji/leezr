<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cadrage F, P0 (ADR-965.1) — what the automations OBSERVED of a company module : since when it is paused (inactive), and
 * when it truly came back (inactive → active, whatever the cause : activation reasons, entitlement, add-on suspension).
 * A resumption date lets automations restart their delays from it, instead of replaying the backlog. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('module_automation_states')) {
            return;
        }
        Schema::create('module_automation_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('module_key', 64);
            $table->timestamp('paused_since')->nullable();
            $table->timestamp('resumed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'module_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('module_automation_states');
    }
};
