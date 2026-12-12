<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-966.20 — RFC 6238 §5.2 : a TOTP code already accepted is never accepted again. The last accepted time step (never
 * the code) is kept per credential ; a code is accepted only for a strictly later step, under a row lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('two_factor_credentials', function (Blueprint $table) {
            $table->unsignedBigInteger('last_totp_timestep')->nullable()->after('last_used_at');
        });
    }

    public function down(): void
    {
        Schema::table('two_factor_credentials', function (Blueprint $table) {
            $table->dropColumn('last_totp_timestep');
        });
    }
};
