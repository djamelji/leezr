<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-967.3 (DM-1B) — supervision : last declared telemetry (untrusted, informative), last applied configuration
 * version, open availability alert of the current offline episode, index of the supervision sweep. Platform tables only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_devices', function (Blueprint $t) {
            $t->json('telemetry')->nullable()->after('platform_info');
            $t->unsignedInteger('applied_config_version')->nullable()->after('config_version');
            $t->ulid('offline_alert_id')->nullable()->after('last_ip');   // security_alerts.id is a ULID
            $t->index(['status', 'last_seen_at'], 'platform_devices_supervision_idx');
        });
        Schema::table('platform_device_sessions', fn (Blueprint $t) => $t->index(['device_id', 'ended_at'], 'platform_device_sessions_open_idx'));
    }

    public function down(): void
    {
        Schema::table('platform_device_sessions', fn (Blueprint $t) => $t->dropIndex('platform_device_sessions_open_idx'));
        Schema::table('platform_devices', function (Blueprint $t) {
            $t->dropIndex('platform_devices_supervision_idx');
            $t->dropColumn(['telemetry', 'applied_config_version', 'offline_alert_id']);
        });
    }
};
