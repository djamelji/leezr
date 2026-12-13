<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mission 2 — users.logins_hourly_24h reads company_audit_logs ACROSS companies by action and time (the existing
 * indexes all start with company_id) : an (action, created_at) index keeps that read a range scan, never a full scan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_audit_logs', function (Blueprint $table) {
            $table->index(['action', 'created_at'], 'company_audit_logs_action_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('company_audit_logs', function (Blueprint $table) {
            $table->dropIndex('company_audit_logs_action_created_at_index');
        });
    }
};
