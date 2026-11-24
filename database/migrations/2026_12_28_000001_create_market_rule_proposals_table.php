<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-897 (Lot 6) — a new dated version of a Market rule is PROPOSED, then validated (by another operator when the
 * four-eyes rule is on) before it exists in market_rule_sets. Additive table, no existing row touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_rule_proposals', function (Blueprint $table) {
            $table->id();
            $table->string('market_key', 10);
            $table->string('domain', 50);
            $table->string('rule_key', 100);
            $table->json('value');
            $table->date('effective_from');
            $table->string('reference');
            $table->string('status', 20)->default('pending'); // pending · published · rejected · withdrawn
            $table->unsignedBigInteger('proposed_by');
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->unsignedBigInteger('market_rule_set_id')->nullable();
            $table->timestamps();
            $table->index(['market_key', 'status']);
            $table->index('market_rule_set_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_rule_proposals');
    }
};
