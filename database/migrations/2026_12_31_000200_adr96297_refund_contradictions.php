<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-962.97 addendum — a provider contradiction (its status disagrees with a terminal local one) stays visible in the
 * Platform reconciliation until an operator closes it with a note ; the history is never erased. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->string('provider_status', 20)->nullable()->after('status');
            $table->timestamp('contradiction_at')->nullable()->after('processed_at');
            $table->string('contradiction', 40)->nullable()->after('contradiction_at');
            $table->timestamp('contradiction_resolved_at')->nullable()->after('contradiction');
            $table->foreignId('contradiction_resolved_by')->nullable()->after('contradiction_resolved_at')->constrained('platform_users')->nullOnDelete();
            $table->string('contradiction_note', 500)->nullable()->after('contradiction_resolved_by');
        });
    }

    public function down(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contradiction_resolved_by');
            $table->dropColumn(['provider_status', 'contradiction_at', 'contradiction', 'contradiction_resolved_at', 'contradiction_note']);
        });
    }
};
