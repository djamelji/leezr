<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ADR-962.91 — why an add-on was deactivated : 'suspension' (cut by the dunning escalation, restored when the company
// pays) vs anything else (cancelled by the company / its subscription — never restored automatically). Additive.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_addon_subscriptions', function (Blueprint $table) {
            $table->string('deactivation_reason', 30)->nullable()->after('deactivated_at');
        });
    }

    public function down(): void
    {
        Schema::table('company_addon_subscriptions', function (Blueprint $table) {
            $table->dropColumn('deactivation_reason');
        });
    }
};
