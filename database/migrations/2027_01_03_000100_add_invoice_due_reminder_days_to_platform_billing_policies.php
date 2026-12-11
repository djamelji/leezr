<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-964.4 — how many days before its due date an invoice the company pays itself is recalled (0 = no reminder).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_billing_policies', function (Blueprint $table) {
            $table->unsignedTinyInteger('invoice_due_reminder_days')->default(3)->after('invoice_due_days');
        });
    }

    public function down(): void
    {
        Schema::table('platform_billing_policies', function (Blueprint $table) {
            $table->dropColumn('invoice_due_reminder_days');
        });
    }
};
