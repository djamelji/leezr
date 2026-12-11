<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing audit lot 3C (ADR-962.88) — commercial notice before a contracted price INCREASE applies (default 30 days,
 * a Leezr commercial policy, not a universal legal period ; configurable in Platform › Paramètres › Facturation).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_billing_policies', function (Blueprint $table) {
            $table->unsignedSmallInteger('price_change_notice_days')->default(30);
        });
    }

    public function down(): void
    {
        Schema::table('platform_billing_policies', function (Blueprint $table) {
            $table->dropColumn('price_change_notice_days');
        });
    }
};
