<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// BILL-SEAT-01 — contractual snapshot of a per-seat add-on (model, metric, included units, unit price) and the high-water
// mark already billed for the period. Additive, nullable, NO backfill : an existing row (null pricing_model) is read and
// billed exactly as before (DECISIONS Q12 : historical companies untouched).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_addon_subscriptions', function (Blueprint $table) {
            $table->string('pricing_model', 20)->nullable()->after('amount_cents');
            $table->string('pricing_metric', 40)->nullable()->after('pricing_model');
            $table->unsignedInteger('included_quantity')->nullable()->after('pricing_metric');
            $table->unsignedInteger('unit_amount_cents')->nullable()->after('included_quantity');
            $table->unsignedInteger('billed_quantity')->nullable()->after('unit_amount_cents');
            $table->date('billed_period_start')->nullable()->after('billed_quantity');
        });
    }

    public function down(): void
    {
        Schema::table('company_addon_subscriptions', function (Blueprint $table) {
            $table->dropColumn(['pricing_model', 'pricing_metric', 'included_quantity', 'unit_amount_cents', 'billed_quantity', 'billed_period_start']);
        });
    }
};
