<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing audit lot 3 (ADR-962.86) — the provenance `catalog_at_subscription` (23 characters) did not fit the
 * VARCHAR(20) column : on MySQL the promotion failed during billing:renew (caught by the clone rehearsal of the DEV
 * catch-up). Widening only, no data touched, reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->string('plan_price_source', 40)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->string('plan_price_source', 20)->nullable()->change();
        });
    }
};
