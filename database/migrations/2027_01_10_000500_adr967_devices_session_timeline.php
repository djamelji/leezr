<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-967.4 (DM-3 server) — connection history distinguishes three instants (ChatGPT review of DM-1B) :
 * last_heartbeat_at (last proof of life), ended_at (estimated loss of connection = last heartbeat for a silence,
 * the act for a suspension / revocation / replacement), closed_at (when Leezr detected and recorded the end).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_device_sessions', function (Blueprint $t) {
            $t->timestamp('last_heartbeat_at')->nullable()->after('started_at');
            $t->timestamp('closed_at')->nullable()->after('ended_at');
        });
    }

    public function down(): void
    {
        Schema::table('platform_device_sessions', fn (Blueprint $t) => $t->dropColumn(['last_heartbeat_at', 'closed_at']));
    }
};
