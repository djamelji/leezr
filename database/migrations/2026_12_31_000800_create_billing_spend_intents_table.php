<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing Lot 6b — one accepted NEW spend settled immediately (docs/bmad/billing-lot6/02-6b-conception.md) : the operation
 * to execute, the accepted canonical quote, its draft invoice (no number), the provider payment, the lifecycle. Persisted
 * BEFORE any provider call ; explicit link intent ↔ invoice ↔ executed operation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_spend_intents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);                       // module_activation | plan_change | subscription_period
            $table->json('payload');                          // what to execute (module keys in activation order…)
            $table->json('quote');                            // accepted canonical lines, subtotal, tax, total, currency
            $table->string('quote_hash', 64);
            $table->unsignedBigInteger('amount_ttc');
            $table->string('currency', 3);
            $table->string('settlement', 10);                 // card | wallet
            $table->string('status', 20)->default('awaiting_payment');
            $table->foreignId('draft_invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->string('provider', 20)->nullable();
            $table->string('provider_payment_id')->nullable()->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('idempotency_key', 100)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->string('failure_reason', 100)->nullable();
            $table->json('result')->nullable();               // executed operation (modules enabled…) / anomaly
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_spend_intents');
    }
};
