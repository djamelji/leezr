<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RC (doc 40) — `awaiting_confirmation` (21 characters, the volume guard of the universal connector) did not fit the
 * 14-character status column : MySQL / MariaDB in strict mode refused the insert (500) ; SQLite (tests) did not check.
 * Widening only — no value changes, no data touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_sync_runs', function (Blueprint $table) {
            $table->string('status', 30)->change();
        });
    }

    public function down(): void
    {
        // never shortened back : a stored `awaiting_confirmation` would no longer fit
    }
};
