<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1-8 — public holidays per Market : DATA (dates and names), never a pay rule (no majoration, no paid-holiday rule is
 * derived from it). Additive and reversible. A Market without rows for a year = « calendar not configured » (said on
 * screen), never guessed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_public_holidays', function (Blueprint $t) {
            $t->id();
            $t->string('market_key', 10);
            $t->date('date');
            $t->string('name', 120);
            $t->string('scope', 60)->default('national'); // national | a region (never applied without a company choice)
            $t->string('source', 200)->nullable();
            $t->timestamps();
            $t->unique(['market_key', 'date', 'scope']);
            $t->index(['market_key', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_public_holidays');
    }
};
