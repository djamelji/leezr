<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-963 addendum 3 — the last measures of the storage surveillance (storage:reconcile) : the Platform screens read
 * them instead of walking the disk on every opening. One row per run ; summary = counts, volumes, capacity, no path
 * of a business document (anomaly paths stay in the command's own report).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_reconcile_runs', function (Blueprint $table) {
            $table->id();
            $table->string('mode', 10); // preview | apply
            $table->json('summary');
            $table->json('companies')->nullable(); // per company : anomaly counts (no path)
            $table->timestamp('ran_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_reconcile_runs');
    }
};
