<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-964.2 — mixed settlement : the part of an accepted spend the wallet pays (reserved at acceptance, under the spend
 * lock) ; the card pays amount_ttc − wallet_amount. 0 = the card pays it all (every intent before this column).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_spend_intents', function (Blueprint $table) {
            $table->unsignedInteger('wallet_amount')->default(0)->after('amount_ttc');
        });
    }

    public function down(): void
    {
        Schema::table('billing_spend_intents', function (Blueprint $table) {
            $table->dropColumn('wallet_amount');
        });
    }
};
