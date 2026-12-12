<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-974 (P1c-5.3) — the keyset walk of the time export (company, date, clock-in, id) reads its page straight from this
 * index (InnoDB appends the primary key) instead of re-sorting every remaining row of the company : measured with
 * EXPLAIN ANALYZE on 120 000 entries, 100 ms → 0.5 ms per page. Additive ; the narrower (company_id, date) index is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_time_entries', function (Blueprint $table) {
            $table->index(['company_id', 'date', 'clock_in'], 'wte_company_date_clock_in');
        });
    }

    public function down(): void
    {
        Schema::table('workforce_time_entries', function (Blueprint $table) {
            $table->dropIndex('wte_company_date_clock_in');
        });
    }
};
