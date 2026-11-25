<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * C2.1 (ADR-907) — conventional populations. Additive :
 *  - normalized professional categories (published data : per convention, or per Market when convention is null) ;
 *  - convention rules carry a canonical population key, so several variants of one provision may coexist at the same
 *    date for different populations (the unique key now includes it ; '' = the general provision) and an annex label ;
 *  - a contract maps its free-text category to a normalized one (confirmed by HR) and justifies a convention exception ;
 *  - an establishment may carry its own convention, with its real activity and a justification ;
 *  - weekly_hours becomes nullable : a days package has no weekly duration (it was forced to 35).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('convention_categories', function (Blueprint $t) {
            $t->id();
            $t->string('market_key', 10);
            $t->foreignId('convention_collective_id')->nullable()->constrained('convention_collectives')->cascadeOnDelete();
            $t->string('key', 64);
            $t->string('label', 160);
            $t->string('source', 160)->nullable();
            $t->string('reference', 500)->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->unique(['market_key', 'convention_collective_id', 'key'], 'conv_cat_unique');
        });

        Schema::table('convention_collective_rules', function (Blueprint $t) {
            $t->string('population_key', 190)->default('')->after('rule_key');
            $t->string('annex', 160)->nullable()->after('population_key');
        });
        Schema::table('convention_collective_rules', function (Blueprint $t) {
            $t->unique(['convention_collective_id', 'domain', 'rule_type', 'rule_key', 'population_key', 'effective_from'], 'ccr_unique_pop');
        });
        Schema::table('convention_collective_rules', function (Blueprint $t) {
            $t->dropUnique('ccr_unique');
        });

        Schema::table('workforce_employment_contracts', function (Blueprint $t) {
            $t->foreignId('category_ref_id')->nullable()->after('classification_coefficient')->constrained('convention_categories')->restrictOnDelete();
            $t->string('convention_exception_reason', 500)->nullable()->after('convention_collective_id');
            $t->decimal('weekly_hours', 5, 2)->nullable()->default(null)->change();
        });
        Schema::table('workforce_establishments', function (Blueprint $t) {
            $t->foreignId('convention_collective_id')->nullable()->after('timezone')->constrained('convention_collectives')->restrictOnDelete();
            $t->string('activity_label', 190)->nullable()->after('convention_collective_id');
            $t->string('convention_justification', 500)->nullable()->after('activity_label');
        });
    }

    public function down(): void
    {
        Schema::table('workforce_establishments', function (Blueprint $t) {
            $t->dropConstrainedForeignId('convention_collective_id');
            $t->dropColumn(['activity_label', 'convention_justification']);
        });
        DB::table('workforce_employment_contracts')->whereNull('weekly_hours')->update(['weekly_hours' => 35.00]);
        Schema::table('workforce_employment_contracts', function (Blueprint $t) {
            $t->dropConstrainedForeignId('category_ref_id');
            $t->dropColumn('convention_exception_reason');
            $t->decimal('weekly_hours', 5, 2)->default(35.00)->nullable(false)->change();
        });
        Schema::table('convention_collective_rules', function (Blueprint $t) {
            $t->unique(['convention_collective_id', 'domain', 'rule_type', 'rule_key', 'effective_from'], 'ccr_unique');
        });
        Schema::table('convention_collective_rules', function (Blueprint $t) {
            $t->dropUnique('ccr_unique_pop');
            $t->dropColumn(['population_key', 'annex']);
        });
        Schema::dropIfExists('convention_categories');
    }
};
