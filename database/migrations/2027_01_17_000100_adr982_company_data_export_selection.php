<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-982 (P2-c) — what a person asked for, kept apart from what was delivered. Additive only : one nullable column.
 * NULL = a complete archive (every existing row, unchanged) ; otherwise {"modules": [...]} = the modules chosen at the
 * request, written once and never rewritten. What the archive actually holds stays in the manifest (files, exclusions).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_data_exports', function (Blueprint $t) {
            $t->json('selection')->nullable()->after('origin');
        });
    }

    public function down(): void
    {
        Schema::table('company_data_exports', function (Blueprint $t) {
            $t->dropColumn('selection');
        });
    }
};
