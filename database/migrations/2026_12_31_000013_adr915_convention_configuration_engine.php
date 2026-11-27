<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-915 — convention-driven configuration engine. Additive only (no data rewritten) :
 *  - convention catalogue : sync runs, traceable versions / amendments, detected changes and their impacts ;
 *  - activity criteria of a convention (activity codes with their source) and activity codes of a JobDomain ;
 *  - conditional preset recommendations (convention, territory, professional categories, effective dates).
 * Prepared on clones ; applying it on leezr / DEV / PROD needs a distinct GO.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('convention_collectives', function (Blueprint $t) {
            $t->json('activity_criteria')->nullable()->after('scope_description'); // {codes:[], source, reference, as_of}
            $t->string('source_ref', 120)->nullable()->after('legal_source_url');  // identifier at the official source
        });
        Schema::table('jobdomains', function (Blueprint $t) {
            $t->json('activity_codes')->nullable(); // {market_key: [activity codes]} — data, never a code branch
        });

        Schema::create('convention_sync_runs', function (Blueprint $t) {
            $t->id();
            $t->string('source', 40);
            $t->string('market_key', 10)->nullable();
            $t->string('status', 20); // running | succeeded | failed | refused
            $t->json('stats')->nullable();
            $t->text('error')->nullable();
            $t->timestamp('started_at');
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });

        Schema::create('convention_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('convention_collective_id')->constrained('convention_collectives')->cascadeOnDelete();
            $t->string('kind', 20);                 // base | amendment
            $t->string('label', 255);
            $t->string('source', 40);
            $t->string('source_ref', 120);          // official identifier of the text
            $t->string('source_url', 500)->nullable();
            $t->date('effective_from')->nullable();
            $t->date('effective_until')->nullable();
            $t->date('published_on')->nullable();
            $t->string('content_hash', 64);
            $t->foreignId('sync_run_id')->nullable()->constrained('convention_sync_runs')->nullOnDelete();
            $t->timestamps();
            $t->unique(['convention_collective_id', 'source', 'source_ref', 'content_hash'], 'conv_versions_unique');
        });

        Schema::create('convention_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('convention_collective_id')->constrained('convention_collectives')->cascadeOnDelete();
            $t->foreignId('convention_version_id')->nullable()->constrained('convention_versions')->nullOnDelete();
            $t->foreignId('convention_collective_rule_id')->nullable()->constrained('convention_collective_rules')->nullOnDelete();
            $t->foreignId('sync_run_id')->nullable()->constrained('convention_sync_runs')->nullOnDelete();
            $t->string('kind', 30);                 // new_convention | new_version | amendment | criteria_changed | rule_added | rule_changed
            $t->string('rule_key', 100)->nullable();
            $t->string('population_key', 191)->nullable();
            $t->date('effective_from')->nullable();
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->string('status', 20)->default('open'); // open | analysed
            $t->timestamps();
            $t->index(['convention_collective_id', 'status']);
        });

        Schema::create('convention_change_impacts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('convention_change_id')->constrained('convention_changes')->cascadeOnDelete();
            $t->foreignId('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
            $t->string('jobdomain_key', 60)->nullable();
            $t->string('item', 120);                // the configuration item concerned (rule key, preset family…)
            $t->string('treatment', 30);            // automatic | legal_review | company_confirmation | preserved
            $t->date('effective_from')->nullable();
            $t->json('detail')->nullable();
            $t->string('status', 20)->default('proposed'); // proposed | accepted | declined
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->unique(['convention_change_id', 'company_id', 'jobdomain_key', 'item'], 'conv_impacts_unique');
        });

        Schema::table('jobdomain_preset_links', function (Blueprint $t) {
            $t->foreignId('convention_collective_id')->nullable()->after('market_key')->constrained('convention_collectives')->nullOnDelete();
            $t->string('subdivision_key', 40)->nullable()->after('convention_collective_id');
            $t->json('categories')->nullable()->after('subdivision_key');
            $t->string('condition_key', 191)->default('')->after('categories'); // canonical, derived : '' = unconditional
            $t->date('effective_from')->nullable()->after('pinned_version');
            $t->date('effective_until')->nullable()->after('effective_from');
        });
        Schema::table('jobdomain_preset_links', function (Blueprint $t) {
            $t->unique(['jobdomain_key', 'market_key', 'kind', 'family_key', 'condition_key'], 'jd_preset_links_cond_unique');
        });
        Schema::table('jobdomain_preset_links', function (Blueprint $t) {
            $t->dropUnique('jd_preset_links_unique');
        });
    }

    public function down(): void
    {
        Schema::table('jobdomain_preset_links', function (Blueprint $t) {
            $t->unique(['jobdomain_key', 'market_key', 'kind', 'family_key'], 'jd_preset_links_unique');
        });
        Schema::table('jobdomain_preset_links', function (Blueprint $t) {
            $t->dropUnique('jd_preset_links_cond_unique');
            $t->dropConstrainedForeignId('convention_collective_id');
            $t->dropColumn(['subdivision_key', 'categories', 'condition_key', 'effective_from', 'effective_until']);
        });
        Schema::dropIfExists('convention_change_impacts');
        Schema::dropIfExists('convention_changes');
        Schema::dropIfExists('convention_versions');
        Schema::dropIfExists('convention_sync_runs');
        Schema::table('jobdomains', fn (Blueprint $t) => $t->dropColumn('activity_codes'));
        Schema::table('convention_collectives', fn (Blueprint $t) => $t->dropColumn(['activity_criteria', 'source_ref']));
    }
};
