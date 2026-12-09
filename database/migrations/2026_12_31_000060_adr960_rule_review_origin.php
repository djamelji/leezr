<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-960 — who validated a rule version (a designated reviewer, or the system on machine-checked evidence) and its proof. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['market_rule_sets', 'convention_collective_rules'] as $t) {
            Schema::table($t, function (Blueprint $table) use ($t) {
                if (! Schema::hasColumn($t, 'review_origin')) {
                    $table->string('review_origin', 16)->nullable()->after('review_status');
                }
                if (! Schema::hasColumn($t, 'review_evidence')) {
                    $table->json('review_evidence')->nullable()->after('legal_review_note');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['market_rule_sets', 'convention_collective_rules'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->dropColumn(['review_origin', 'review_evidence']));
        }
    }
};
