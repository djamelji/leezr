<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// ADR-962.92 — why a company is suspended : 'billing' (the dunning escalation — lifted automatically when the company
// pays) vs 'manual' (a Platform decision : fraud, security, contract — NEVER lifted by a payment). Additive ; the
// backfill classifies the companies already suspended : one whose subscription the dunning suspended is 'billing',
// any other is 'manual' (conservative : a payment never lifts a suspension we cannot attribute to the dunning).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('suspension_reason', 30)->nullable()->after('status');
        });

        $billing = DB::table('subscriptions')->where('status', 'suspended')->pluck('company_id')->unique()->all();
        DB::table('companies')->where('status', 'suspended')->whereIn('id', $billing)->update(['suspension_reason' => 'billing']);
        DB::table('companies')->where('status', 'suspended')->whereNull('suspension_reason')->update(['suspension_reason' => 'manual']);
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('suspension_reason');
        });
    }
};
