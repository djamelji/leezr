<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-898 (Lot 7) — one receipt per expense, usable ONLY once an antivirus engine declared it clean. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_expenses', function (Blueprint $table) {
            $table->string('receipt_path')->nullable();
            $table->string('receipt_name')->nullable();
            $table->string('receipt_mime', 100)->nullable();
            $table->unsignedInteger('receipt_size')->nullable();
            $table->string('receipt_status', 20)->nullable(); // clean · refused · scan_failed
            $table->string('receipt_engine', 30)->nullable();
            $table->timestamp('receipt_scanned_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workforce_expenses', function (Blueprint $table) {
            $table->dropColumn(['receipt_path', 'receipt_name', 'receipt_mime', 'receipt_size', 'receipt_status', 'receipt_engine', 'receipt_scanned_at']);
        });
    }
};
