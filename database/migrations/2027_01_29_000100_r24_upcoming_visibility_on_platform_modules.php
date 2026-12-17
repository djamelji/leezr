<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// R2.4 (ChatGPT Q3, 2026-12-17) — editorial visibility of a module « en préparation » in the Company catalogue, decided by
// Platform. Shown only when the module is ALSO preview and relevant to the company's JobDomain ; never a price, never an
// action. Additive, default false (nothing is announced until Platform says so).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_modules', function (Blueprint $table) {
            $table->boolean('show_as_upcoming')->default(false)->after('is_sellable');
        });
    }

    public function down(): void
    {
        Schema::table('platform_modules', function (Blueprint $table) {
            $table->dropColumn('show_as_upcoming');
        });
    }
};
