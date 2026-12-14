<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-D.2 (2026-12-14) — the antivirus verdict of an uploaded proof, recorded WITH the row when it is appended (the tables
 * stay append-only : the verdict is never written afterwards). A row without it predates the analysis : its proof is kept,
 * never deleted, but neither downloaded, exported nor retained as the basis of a decision.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['workforce_dsn_gateway_returns', 'workforce_dpae_records'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->string('proof_scan_engine', 40)->nullable();
                $table->timestamp('proof_scanned_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['workforce_dsn_gateway_returns', 'workforce_dpae_records'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->dropColumn(['proof_scan_engine', 'proof_scanned_at']));
        }
    }
};
