<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-872 (Workforce 6.0 phase 6) — AI assistant: per-company activation (OFF by default, D-10), budget, tool-call
 * journal, typed drafts (level 2 outputs, never applied by the AI), standing orders (level 3, capped, suspendable).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_assistant_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $t->boolean('enabled')->default(false);
            $t->unsignedInteger('monthly_request_cap')->default(200);
            $t->string('provider_acknowledged', 60)->nullable();       // provider shown to the admin at activation
            $t->boolean('orders_suspended')->default(false);           // « Suspendre l'IA » stops every standing order
            $t->foreignId('enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('enabled_at')->nullable();
            $t->timestamps();
        });

        Schema::create('ai_tool_calls', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedBigInteger('api_client_id')->nullable();
            $t->string('channel', 12);                                 // assistant | mcp | order
            $t->string('request_id', 40);
            $t->string('tool', 60);
            $t->unsignedTinyInteger('level');
            $t->string('status', 10);                                  // ok | refused | error
            $t->string('refusal', 120)->nullable();
            $t->unsignedInteger('duration_ms')->default(0);
            $t->dateTime('created_at');
            $t->index(['company_id', 'created_at'], 'ai_tool_calls_company_time_idx');
        });

        Schema::create('ai_drafts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('tool', 60);
            $t->string('kind', 30);                                    // message | replacement
            $t->json('payload');
            $t->string('status', 12)->default('draft');                // draft | applied | discarded
            $t->string('origin', 60);                                  // ai:{request_id} | mcp:{client}
            $t->timestamps();
        });

        Schema::create('ai_standing_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('tool', 60);
            $t->string('schedule', 20)->default('weekly_monday');
            $t->unsignedInteger('max_actions')->default(20);
            $t->string('status', 10)->default('active');               // active | paused
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('last_run_at')->nullable();
            $t->unsignedInteger('last_count')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['ai_standing_orders', 'ai_drafts', 'ai_tool_calls', 'ai_assistant_settings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
