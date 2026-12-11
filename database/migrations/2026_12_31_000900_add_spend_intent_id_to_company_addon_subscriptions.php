<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Billing Lot 6b — explicit financial link of an add-on activation to the spend intent that prepaid it (null = invoiced
// by the historical activation path). Additive, nullable : no existing row changes.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_addon_subscriptions', function (Blueprint $table) {
            $table->unsignedBigInteger('spend_intent_id')->nullable()->after('deactivation_reason')->index();
        });
    }

    public function down(): void
    {
        Schema::table('company_addon_subscriptions', function (Blueprint $table) {
            $table->dropIndex(['spend_intent_id']);
            $table->dropColumn('spend_intent_id');
        });
    }
};
