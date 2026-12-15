<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-5 — the contract template a COMPANY chooses for one of its job roles (its own, its personalised copy or a Platform
 * one), by template code : every version of that template serves the role. Null : the trade's association applies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_job_roles', function (Blueprint $table) {
            $table->string('contract_template_code', 120)->nullable()->after('preset_item_key');
        });
    }

    public function down(): void
    {
        Schema::table('workforce_job_roles', function (Blueprint $table) {
            $table->dropColumn('contract_template_code');
        });
    }
};
