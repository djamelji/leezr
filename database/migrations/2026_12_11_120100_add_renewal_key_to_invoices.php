<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing audit lot 3 (ADR-962.86) — persistent uniqueness of renewal invoices. The renewal checked « an invoice
 * already exists for this period » without a lock or a constraint : two concurrent runs (late scheduler + --async
 * jobs) could both pass it. `renewal_key` = renewal:{subscription}:{start}:{end}, UNIQUE, set only on renewal
 * invoices and cleared when an invoice is voided (a voided renewal can be issued again). Existing rows stay null :
 * no backfill (no duplicate exists on DEV — checked before).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('renewal_key', 80)->nullable()->unique()->after('subscription_id');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['renewal_key']);
            $table->dropColumn('renewal_key');
        });
    }
};
