<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-962.97 addendum 2 — a restitution the provider reversed (money came back) is regularized by a new restitution
 * that reuses its credit note : the link is kept. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->foreignId('regularizes_refund_id')->nullable()->after('credit_note_id')->constrained('payment_refunds')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('regularizes_refund_id');
        });
    }
};
