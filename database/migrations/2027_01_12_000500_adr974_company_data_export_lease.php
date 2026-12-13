<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-974.2 (P1c-5.4b) — possession of an export build : the delivery that may claim it (dispatch_token), the monotone
 * fencing token (attempt), the attempt's unique identity (lease_owner) and its lease. Additive ; existing rows keep
 * attempt 0 and no lease (a historical RUNNING row is reconciled by its age, never rewritten otherwise).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_data_exports', function (Blueprint $table) {
            $table->string('dispatch_token', 40)->nullable()->after('status');
            $table->unsignedInteger('attempt')->default(0)->after('dispatch_token');
            $table->string('lease_owner', 120)->nullable()->after('attempt');
            $table->timestamp('lease_expires_at')->nullable()->after('lease_owner');
            $table->timestamp('last_heartbeat_at')->nullable()->after('lease_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('company_data_exports', function (Blueprint $table) {
            $table->dropColumn(['dispatch_token', 'attempt', 'lease_owner', 'lease_expires_at', 'last_heartbeat_at']);
        });
    }
};
