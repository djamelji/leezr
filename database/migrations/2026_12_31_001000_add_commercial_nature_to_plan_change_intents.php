<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-964.1 (E) — a plan change made by Platform carries its commercial nature (commercial / gesture / derogation) and
 * the operator's reason. Additive, nullable : self-service changes and history keep NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_change_intents', function (Blueprint $table) {
            $table->string('commercial_nature', 20)->nullable()->after('timing');
            $table->string('commercial_reason', 500)->nullable()->after('commercial_nature');
        });
    }

    public function down(): void
    {
        Schema::table('plan_change_intents', function (Blueprint $table) {
            $table->dropColumn(['commercial_nature', 'commercial_reason']);
        });
    }
};
