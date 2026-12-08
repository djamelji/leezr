<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-952 (owner decision 2026-12-08) — deferred payment (invoice at 30 days) is RESERVED to companies a Platform
 * user authorised. Additive : false for every company, existing ones included (no automatic authorisation —
 * ongoing subscriptions and options keep running ; only NEW paid activations are concerned).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('companies', 'deferred_payment_allowed')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->boolean('deferred_payment_allowed')->default(false)->after('financial_freeze');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('companies', 'deferred_payment_allowed')) {
            Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('deferred_payment_allowed'));
        }
    }
};
