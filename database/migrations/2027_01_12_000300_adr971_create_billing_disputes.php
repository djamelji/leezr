<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-971 — the canonical record of a payment dispute (Stripe) : the dispute, each real funds movement (one per Stripe
 * balance transaction) and the history of the events received. Additive : no existing table is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_disputes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $t->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $t->string('provider_key', 20)->default('stripe');
            $t->string('provider_dispute_id', 100)->unique();
            $t->string('provider_charge_id', 100)->nullable();
            $t->string('provider_payment_intent_id', 100)->nullable();
            $t->unsignedBigInteger('amount');                 // disputed amount, cents (may differ from the payment)
            $t->char('currency', 3);
            $t->string('reason', 50)->nullable();
            $t->string('status', 40);                         // Stripe status, as last applied
            $t->string('outcome', 20)->nullable();            // won | lost | warning_closed | prevented ; null while open
            $t->timestamp('evidence_due_by')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamp('last_event_at')->nullable();       // Stripe time of the last APPLIED event (ADR-971.9 ordering)
            $t->boolean('needs_provider_check')->default(false); // contradictory outcomes the events cannot order
            $t->timestamp('claim_written_off_at')->nullable(); // human decision (ADR-971 §3), never deduced from « lost »
            $t->unsignedBigInteger('claim_written_off_by')->nullable();
            $t->string('claim_write_off_reason', 500)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'outcome'], 'billing_disputes_company_outcome');
        });

        Schema::create('billing_dispute_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->foreignId('dispute_id')->constrained('billing_disputes')->cascadeOnDelete();
            $t->string('provider_balance_transaction_id', 100)->unique();
            $t->string('kind', 20);                           // withdrawal | reinstatement
            $t->unsignedBigInteger('amount');                 // funds moved, cents, positive
            $t->bigInteger('fee')->default(0);                // > 0 : fee charged ; < 0 : fee returned
            $t->char('currency', 3);                          // SETTLEMENT currency of the balance transaction
            $t->decimal('exchange_rate', 18, 9)->nullable();  // Stripe's rate, kept as EVIDENCE only — never used to convert (ADR-971.10)
            $t->timestamp('occurred_at')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('billing_dispute_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dispute_id')->constrained('billing_disputes')->cascadeOnDelete();
            $t->string('provider_event_id', 100)->nullable();
            $t->string('event_type', 60);
            $t->string('status', 40);
            $t->boolean('applied')->default(true);           // false : an older snapshot, recorded but not applied to the status
            $t->timestamp('received_at')->nullable();
            $t->unique(['dispute_id', 'provider_event_id'], 'billing_dispute_events_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_dispute_events');
        Schema::dropIfExists('billing_dispute_movements');
        Schema::dropIfExists('billing_disputes');
    }
};
