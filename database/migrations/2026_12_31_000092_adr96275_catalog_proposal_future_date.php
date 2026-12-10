<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-962.75 — the system proposal of ADR-962.71 was dated the day it was written ; the approval re-checks that the date
 * of effect is still in the FUTURE, so it could never be validated (and only its author may withdraw it : the system).
 * Its date of effect moves to the first day of next month. Only the still-pending system proposal is touched ; idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('market_rule_proposals')) {
            return;
        }
        DB::table('market_rule_proposals')->where('rule_key', 'absence_type_catalog')->where('status', 'pending')->where('proposed_by', 0)
            ->whereDate('effective_from', '<=', now()->toDateString())
            ->update(['effective_from' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // nothing to restore : the former date could not be approved
    }
};
