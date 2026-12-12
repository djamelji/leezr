<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-968.2 — the canonical lifecycle journal of subscriptions : one row per effective transition (start, trial, conversion,
 * cancellation and its reason, expiry, suspension, recovery, supersession, plan change), with the recurring amount and its
 * currency at that instant. Churn and trial conversion are computed from it (never from status + updated_at). Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_lifecycle_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->string('event', 40);
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30)->nullable();
            $t->string('reason', 60)->nullable();
            $t->string('plan_key', 60)->nullable();
            $t->string('interval', 20)->nullable();
            $t->unsignedBigInteger('monthly_amount_cents')->nullable(); // recurring HT amount at this instant (BillingMetricsCalculationService)
            $t->char('currency', 3)->nullable();
            $t->string('source', 20)->default('live'); // live · baseline (state at installation) · audit_backfill
            $t->json('metadata')->nullable();
            $t->timestamp('occurred_at');
            $t->timestamp('created_at')->nullable();
            $t->index(['event', 'occurred_at'], 'sle_event_occurred_idx');
            $t->index(['subscription_id', 'occurred_at'], 'sle_sub_occurred_idx');
            $t->index(['company_id', 'occurred_at'], 'sle_company_occurred_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_lifecycle_events');
    }
};
