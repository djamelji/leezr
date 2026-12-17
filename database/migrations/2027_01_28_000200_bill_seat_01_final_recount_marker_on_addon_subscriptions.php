<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// BILL-SEAT-01 (ChatGPT, 2026-12-17) — durable « pending final recount » marker of a per-seat add-on : when the final
// recount run at a cancellation fails, the moment of the cancellation and the head-count at that moment are kept here
// until the daily recount settles them (once). Additive, nullable, no backfill.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_addon_subscriptions', function (Blueprint $table) {
            $table->timestamp('seat_settlement_due_at')->nullable()->after('billed_period_start');
            $table->unsignedInteger('seat_settlement_quantity')->nullable()->after('seat_settlement_due_at');
        });
    }

    public function down(): void
    {
        Schema::table('company_addon_subscriptions', function (Blueprint $table) {
            $table->dropColumn(['seat_settlement_due_at', 'seat_settlement_quantity']);
        });
    }
};
