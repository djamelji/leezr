<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-967.1 (DM-2) — additive :
 * - platform_devices.responsible_user_id : the operator currently answerable for the device (approver at first,
 *   transferable explicitly) ; its rights cap the device's capabilities.
 * - platform_device_pairings.approved_grant : the decision taken at approval (name, application, capabilities,
 *   responsible operator). The device is created or re-attached only at token exchange, in the same transaction as
 *   its credentials : an approval that expires before the exchange leaves no active device without credentials.
 * - platform_device_tokens.family_expires_at : absolute lifetime of a refresh chain (365 days by default) ; consumed
 *   tokens are kept while their family is alive so that a late reuse is still detected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_devices', function (Blueprint $t) {
            $t->foreignId('responsible_user_id')->nullable()->after('approved_at')->constrained('platform_users')->nullOnDelete();
        });

        Schema::table('platform_device_pairings', function (Blueprint $t) {
            $t->json('approved_grant')->nullable()->after('declared_info');
        });

        Schema::table('platform_device_tokens', function (Blueprint $t) {
            $t->dateTime('family_expires_at')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('platform_device_tokens', fn (Blueprint $t) => $t->dropColumn('family_expires_at'));
        Schema::table('platform_device_pairings', fn (Blueprint $t) => $t->dropColumn('approved_grant'));
        Schema::table('platform_devices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('responsible_user_id');
        });
    }
};
