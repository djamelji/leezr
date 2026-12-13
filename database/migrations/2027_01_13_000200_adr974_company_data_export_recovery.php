<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-974.5 (P1c-5.6) — recovery after interruption :
 *  - recoveries : the recovery budget actually spent (re-queues), distinct from `attempt` (the fencing token, which only
 *    grows at a claim) — a failure BEFORE any claim (worker lost, disk) consumes it too ;
 *  - last_error : the stable code of the last temporary failure (the final one stays in `error`) ;
 *  - abandoned_artifacts : the private directories of interrupted attempts, kept until their physical cleanup is PROVEN
 *    safe (machine lock held : their process can no longer use them) ;
 *  - (status, lease_expires_at) : the frequent reconciliation reads only its candidates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_data_exports', function (Blueprint $table) {
            $table->unsignedTinyInteger('recoveries')->default(0)->after('attempt');
            $table->string('last_error', 60)->nullable()->after('error');
            $table->json('abandoned_artifacts')->nullable();
            $table->index(['status', 'lease_expires_at'], 'cde_status_lease_idx');
        });
    }

    public function down(): void
    {
        Schema::table('company_data_exports', function (Blueprint $table) {
            $table->dropIndex('cde_status_lease_idx');
            $table->dropColumn(['recoveries', 'last_error', 'abandoned_artifacts']);
        });
    }
};
