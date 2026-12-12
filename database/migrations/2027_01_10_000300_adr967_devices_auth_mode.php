<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-967.2 (DM-2.1) — persistent authentication mode (browser_cookie | native_bearer), fixed at pairing start,
 * acknowledged by the approver, carried by the device and by every token of its families. Platform tables only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_device_pairings', fn (Blueprint $t) => $t->string('auth_mode', 16)->default('native_bearer')->after('status'));
        Schema::table('platform_devices', fn (Blueprint $t) => $t->string('auth_mode', 16)->nullable()->after('kind'));
        Schema::table('platform_device_tokens', fn (Blueprint $t) => $t->string('auth_mode', 16)->default('native_bearer')->after('type'));
    }

    public function down(): void
    {
        Schema::table('platform_device_tokens', fn (Blueprint $t) => $t->dropColumn('auth_mode'));
        Schema::table('platform_devices', fn (Blueprint $t) => $t->dropColumn('auth_mode'));
        Schema::table('platform_device_pairings', fn (Blueprint $t) => $t->dropColumn('auth_mode'));
    }
};
