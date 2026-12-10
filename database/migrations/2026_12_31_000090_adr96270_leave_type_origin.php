<?php

use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-962.70 — the EXACT origin of each existing absence type, written once in metadata.origin where none is recorded :
 *   legacy_seed : a system type of the historical coded reference list (no versioned Market reference was used) ;
 *   company     : created by the Company ;
 *   unknown     : provenance that cannot be established (never guessed as « market »).
 * A recorded origin (the convention copies : « convention ») is never touched. Nothing else changes : no field, no
 * policy, no balance, no ledger. Idempotent ; `down()` removes only the origins it wrote.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('workforce_leave_types')->orderBy('id')->each(function ($t) {
            $meta = json_decode((string) $t->metadata, true) ?: [];
            if (isset($meta['origin'])) {
                return;
            }
            $reference = collect(LeaveTypeSeeder::typesForMarket((string) ($t->market_key ?: 'FR')))->pluck('code')->all();
            $meta['origin'] = match (true) {
                (bool) $t->is_system && in_array($t->code, $reference, true) => 'legacy_seed',
                ! $t->is_system => 'company',
                default => 'unknown',
            };
            $meta['origin_recorded_by'] = 'adr-962.70';
            DB::table('workforce_leave_types')->where('id', $t->id)->update(['metadata' => json_encode($meta)]);
        });
    }

    public function down(): void
    {
        DB::table('workforce_leave_types')->whereNotNull('metadata')->orderBy('id')->each(function ($t) {
            $meta = json_decode((string) $t->metadata, true) ?: [];
            if (($meta['origin_recorded_by'] ?? null) === 'adr-962.70') {
                unset($meta['origin'], $meta['origin_recorded_by']);
                DB::table('workforce_leave_types')->where('id', $t->id)->update(['metadata' => $meta ? json_encode($meta) : null]);
            }
        });
    }
};
