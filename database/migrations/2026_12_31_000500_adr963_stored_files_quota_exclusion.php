<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-963 addendum 2 — why a physically present file is out of the commercial quota : `retained` (withdrawn by the
 * Company, kept by Leezr for traceability, ADR-771), `unreferenced` (recovered upload no document refers to). Null for a
 * file counted normally or out of quota by its purpose (temporary).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stored_files', function (Blueprint $table) {
            $table->string('quota_exclusion', 30)->nullable()->after('counts_quota');
        });
    }

    public function down(): void
    {
        Schema::table('stored_files', function (Blueprint $table) {
            $table->dropColumn('quota_exclusion');
        });
    }
};
