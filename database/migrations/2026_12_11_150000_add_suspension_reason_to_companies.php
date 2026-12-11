<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// ADR-962.92 — why a company is suspended : 'billing' (the dunning escalation — lifted automatically when the company
// pays) vs 'manual' (a Platform decision : fraud, security, contract — NEVER lifted by a payment). Additive ; the
// backfill classifies the companies already suspended : 'billing' only with a subscription the dunning suspended and no
// Platform suspension as last Platform decision ; any other is 'manual' (a payment never lifts what we cannot attribute).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('suspension_reason', 30)->nullable()->after('status');
        });

        // 'billing' needs BOTH : a subscription the dunning suspended AND no Platform suspension as the last Platform
        // decision on the company (a suspended subscription alone does not prove the company suspension is financial).
        foreach (DB::table('companies')->where('status', 'suspended')->pluck('id') as $id) {
            $lastPlatform = DB::table('platform_audit_logs')->where('target_type', 'company')->where('target_id', (string) $id)
                ->whereIn('action', ['company.suspended', 'company.reactivated'])->orderByDesc('id')->value('action');
            $dunning = DB::table('subscriptions')->where('company_id', $id)->where('status', 'suspended')->exists();
            DB::table('companies')->where('id', $id)->update(['suspension_reason' => $dunning && $lastPlatform !== 'company.suspended' ? 'billing' : 'manual']);
        }
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('suspension_reason');
        });
    }
};
