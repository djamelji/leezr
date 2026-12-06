<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-938 — the system seeder installed IDCC 3248 with three FICTITIOUS rules (« indicatif », test data) and made it the
 * only active convention of the market. The convention itself is real (official referential) : kept. Its test rules are
 * removed only if they were never validated ; it leaves the generic activation only when no company, establishment or
 * contract uses it (confirmed choices are never touched).
 */
return new class extends Migration
{
    private const TEST_RULES = ['contribution_cc_mutuelle', 'contribution_cc_prevoyance', 'seniority_bonus_cc_metallurgie'];

    public function up(): void
    {
        if (! Schema::hasTable('convention_collectives')) {
            return;
        }
        $cc = DB::table('convention_collectives')->where('idcc', '3248')->where('market_key', 'FR')->first();
        if (! $cc) {
            return;
        }
        DB::table('convention_collective_rules')->where('convention_collective_id', $cc->id)->whereIn('rule_key', self::TEST_RULES)
            ->where('source', 'like', 'CC Métallurgie Art.%')->where(fn ($q) => $q->whereNull('review_status')->orWhere('review_status', '!=', 'validated'))->delete();
        $used = DB::table('companies')->where('default_convention_collective_id', $cc->id)->exists()
            || (Schema::hasTable('workforce_establishments') && DB::table('workforce_establishments')->where('convention_collective_id', $cc->id)->exists())
            || DB::table('workforce_employment_contracts')->where('convention_collective_id', $cc->id)->exists();
        if (! $used) {
            DB::table('convention_collectives')->where('id', $cc->id)->update(['is_active' => false]);
        }
    }

    public function down(): void {}
};
