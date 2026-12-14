<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M-D.3 (K3, 2026-12-14) — the transport qualifications (FIMO, FCO, driver card, ADR certificate) become `sectoral` :
 * offered only to a company whose JobDomain proposes them. Additive and idempotent : no activation, document or right is
 * touched (what a company already uses stays visible — SectorDocuments).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_types')) {
            return;
        }
        foreach (DB::table('document_types')->whereNull('company_id')->whereIn('code', ['fimo', 'fco', 'driver_card', 'adr_certificate'])->get(['id', 'validation_rules']) as $t) {
            $rules = json_decode((string) $t->validation_rules, true) ?: [];
            if (($rules['sectoral'] ?? false) !== true) {
                DB::table('document_types')->where('id', $t->id)->update(['validation_rules' => json_encode(['sectoral' => true] + $rules)]);
            }
        }
    }

    public function down(): void
    {
        // additive : nothing to undo
    }
};
