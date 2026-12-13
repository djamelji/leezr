<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P3-a — a module activation or deactivation that takes effect at a date (end of the paid period, a chosen date).
 * Modeled on plan_change_intents. The activation reasons stay the only source of truth : an intent only says what the
 * engine will be asked to do, and when ; it is re-checked when it falls due. Additive : nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_lifecycle_intents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('module_key', 60);
            $table->string('action', 20);                  // activate | deactivate
            $table->string('timing', 20);                  // end_of_period | chosen_date
            $table->timestamp('effective_at');
            $table->boolean('cascade')->default(false);    // ADR-821 : dependents, explicitly confirmed
            $table->json('dependents')->nullable();        // the dependents confirmed when it was scheduled
            $table->json('price_snapshot')->nullable();    // activation : the monthly prices accepted (never a consent to another price)
            $table->string('status', 20)->default('scheduled'); // scheduled | executed | cancelled | failed
            $table->string('failure_reason', 60)->nullable();
            $table->unsignedBigInteger('requested_by_user_id')->nullable();
            $table->unsignedBigInteger('requested_by_platform_user_id')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'module_key', 'status']);
            $table->index(['status', 'effective_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('module_lifecycle_intents');
    }
};
