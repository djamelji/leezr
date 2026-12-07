<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-944 — the payment of a settlement receipt : declared (payment date) vs confirmed by a recorded bank reconciliation (additive). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('workforce_exit_documents', 'payment_confirmation')) {
            Schema::table('workforce_exit_documents', function (Blueprint $t) {
                $t->json('payment_confirmation')->nullable()->after('handover');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('workforce_exit_documents', 'payment_confirmation')) {
            Schema::table('workforce_exit_documents', fn (Blueprint $t) => $t->dropColumn('payment_confirmation'));
        }
    }
};
