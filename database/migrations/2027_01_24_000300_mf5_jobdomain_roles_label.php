<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// MF-5 — the role's own name. A job role is named by its job sheet (one source) ; an administrative role, which has no
// job sheet, keeps the name Platform gave it (null = the name of its access, as backfilled).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jobdomain_roles', function (Blueprint $table) {
            $table->string('label', 120)->nullable()->after('key');
        });
    }

    public function down(): void
    {
        Schema::table('jobdomain_roles', function (Blueprint $table) {
            $table->dropColumn('label');
        });
    }
};
