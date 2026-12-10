<?php

use App\Core\Workforce\LeaveType;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-962.69 (C2, owner's decision 2026-12-10) — a NON-statutory monthly reference type (RTT : agreement / company
 * policy) provisioned BEFORE ADR-959.6 never got « acquisition: to_configure » : it acquired without any Company
 * decision. Its FUTURE acquisition is frozen until the Company confirms it (the confirmation sets the month it applies
 * from, as for a new company). Nothing already acquired is touched : no balance, no ledger entry. A type the Company
 * already configured (acquisition set, or policy confirmed) is left alone. Reversible : `down()` removes only the
 * marks this migration wrote.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('workforce_leave_types')->where('is_system', true)->where('accrual_mode', LeaveType::ACCRUAL_MONTHLY)->orderBy('id')
            ->each(function ($t) {
                $reference = collect(LeaveTypeSeeder::typesForMarket((string) ($t->market_key ?: 'FR')))->firstWhere('code', $t->code);
                $basis = $reference['legal_basis'] ?? null;
                if (! $basis || $basis === 'statutory') {
                    return; // statutory paid leave acquires by law ; unknown provenance is not guessed
                }
                $meta = json_decode((string) $t->metadata, true) ?: [];
                if (isset($meta['acquisition']) || ($meta['policy']['status'] ?? null) === 'confirmed') {
                    return; // the Company already decided
                }
                $meta['legal_basis'] ??= $basis;
                $meta['acquisition'] = ['status' => 'to_configure', 'frozen_by' => 'adr-962.69', 'frozen_at' => now()->toDateString()];
                DB::table('workforce_leave_types')->where('id', $t->id)->update(['metadata' => json_encode($meta), 'updated_at' => now()]);
            });
    }

    public function down(): void
    {
        DB::table('workforce_leave_types')->whereNotNull('metadata')->orderBy('id')->each(function ($t) {
            $meta = json_decode((string) $t->metadata, true) ?: [];
            if (($meta['acquisition']['frozen_by'] ?? null) === 'adr-962.69' && ($meta['acquisition']['status'] ?? null) === 'to_configure') {
                unset($meta['acquisition']);
                DB::table('workforce_leave_types')->where('id', $t->id)->update(['metadata' => $meta ? json_encode($meta) : null]);
            }
        });
    }
};
