<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-962.97 — a restitution of collected money and its life cycle (additive). The payment stays the collection, the
 * credit note stays the accounting document, the wallet ledger stays the wallet movement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->foreignId('credit_note_id')->nullable()->constrained('credit_notes')->nullOnDelete();
            $table->unsignedBigInteger('amount'); // minor unit
            $table->string('currency', 3);
            $table->string('destination', 10); // bank | wallet
            $table->string('status', 12); // requested | pending | succeeded | failed | canceled
            $table->string('origin', 20); // platform | provider | payment_after_void
            $table->string('provider', 30)->nullable();
            $table->string('provider_refund_id', 120)->nullable();
            $table->string('idempotency_key', 191)->unique();
            $table->string('reason_internal', 500)->nullable();
            $table->string('reason_public', 255)->nullable();
            $table->string('failure_code', 60)->nullable();
            $table->string('last_error', 500)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('platform_users')->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_refund_id']);
            $table->index(['payment_id', 'status']);
            $table->index(['company_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
    }
};
