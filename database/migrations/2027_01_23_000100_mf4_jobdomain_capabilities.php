<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * MF-4 (C5 / C6) — the Platform-administered overlay of a trade's declared capabilities (population dimensions and
 * values, act presets, activities). NULL = the trade's code defaults ; a block present replaces the code block.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('jobdomains', 'capabilities')) {
            Schema::table('jobdomains', function (Blueprint $table) {
                $table->json('capabilities')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('jobdomains', 'capabilities')) {
            Schema::table('jobdomains', function (Blueprint $table) {
                $table->dropColumn('capabilities');
            });
        }
    }
};
