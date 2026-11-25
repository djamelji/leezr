<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C1 (ADR-907) — universal rule engine, ADDITIVE only (every existing row keeps its effect) :
 *  - dated Market rule versions get a geographic scope (national | a Market subdivision), an explicit articulation
 *    (null = the historical behaviour coded in the resolver), a review status (to_review | validated) and the legal
 *    review trace (reviewer, date, note, reviewed value) ; existing rows = « to_review » (never « validated » : no
 *    review is simulated) ;
 *  - proposals carry the articulation and the scope ;
 *  - convention rules get the same review status : a convention rule applies only once VALIDATED ;
 *  - Markets declare their admitted time zones and their subdivisions (regions / territories) ;
 *  - companies get establishments (legal entity, zone, subdivision) ; a work location may belong to one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_rule_sets', function (Blueprint $t) {
            $t->string('scope', 40)->default('national')->after('rule_key');
            $t->json('articulation')->nullable()->after('value');
            $t->string('review_status', 16)->default('to_review')->after('reference');
            $t->json('reviewed_value')->nullable()->after('review_status');
            $t->unsignedBigInteger('legal_reviewed_by')->nullable()->after('reviewed_value');
            $t->timestamp('legal_reviewed_at')->nullable()->after('legal_reviewed_by');
            $t->string('legal_review_note', 500)->nullable()->after('legal_reviewed_at');
        });
        Schema::table('market_rule_sets', function (Blueprint $t) {
            $t->unique(['market_key', 'domain', 'rule_key', 'scope', 'effective_from'], 'mrs_scope_unique');
        });
        Schema::table('market_rule_sets', function (Blueprint $t) {
            $t->dropUnique('mrs_unique');
        });

        if (Schema::hasTable('market_rule_proposals')) {
            Schema::table('market_rule_proposals', function (Blueprint $t) {
                $t->string('scope', 40)->default('national')->after('rule_key');
                $t->json('articulation')->nullable()->after('value');
            });
        }

        Schema::table('convention_collective_rules', function (Blueprint $t) {
            $t->string('review_status', 16)->default('to_review');
            $t->json('reviewed_value')->nullable();
            $t->unsignedBigInteger('legal_reviewed_by')->nullable();
            $t->timestamp('legal_reviewed_at')->nullable();
            $t->string('legal_review_note', 500)->nullable();
        });

        Schema::table('markets', function (Blueprint $t) {
            $t->json('admitted_timezones')->nullable()->after('timezone');
        });

        Schema::create('market_subdivisions', function (Blueprint $t) {
            $t->id();
            $t->string('market_key', 10);
            $t->string('key', 40);
            $t->string('name', 120);
            $t->string('timezone', 64)->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamps();
            $t->unique(['market_key', 'key']);
            $t->foreign('market_key')->references('key')->on('markets')->cascadeOnUpdate()->restrictOnDelete();
        });

        Schema::create('workforce_establishments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name', 160);
            $t->string('legal_identifier', 40)->nullable();
            $t->string('subdivision_key', 40)->nullable();
            $t->string('timezone', 64)->nullable();
            $t->string('address', 255)->nullable();
            $t->boolean('is_primary')->default(false);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'archived_at']);
        });

        Schema::table('workforce_work_locations', function (Blueprint $t) {
            $t->foreignId('establishment_id')->nullable()->after('company_id')->constrained('workforce_establishments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('workforce_work_locations', function (Blueprint $t) {
            $t->dropConstrainedForeignId('establishment_id');
        });
        Schema::dropIfExists('workforce_establishments');
        Schema::dropIfExists('market_subdivisions');
        Schema::table('markets', fn (Blueprint $t) => $t->dropColumn('admitted_timezones'));
        Schema::table('convention_collective_rules', fn (Blueprint $t) => $t->dropColumn(['review_status', 'reviewed_value', 'legal_reviewed_by', 'legal_reviewed_at', 'legal_review_note']));
        if (Schema::hasTable('market_rule_proposals')) {
            Schema::table('market_rule_proposals', fn (Blueprint $t) => $t->dropColumn(['scope', 'articulation']));
        }
        Schema::table('market_rule_sets', function (Blueprint $t) {
            $t->unique(['market_key', 'domain', 'rule_key', 'effective_from'], 'mrs_unique');
        });
        Schema::table('market_rule_sets', function (Blueprint $t) {
            $t->dropUnique('mrs_scope_unique');
            $t->dropColumn(['scope', 'articulation', 'review_status', 'reviewed_value', 'legal_reviewed_by', 'legal_reviewed_at', 'legal_review_note']);
        });
    }
};
