<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-916 — convention automation (additive) :
 *  - official texts of the conventions (articles, versioned by content) ;
 *  - provenance of every extracted provision (article, excerpt, extractor, confidence) ;
 *  - conventions DECLARED by a company at the official registry (DSN declarations) ;
 *  - compiled presets per convention × professional category × effective date (refreshed after each validation).
 * Prepared on clones ; leezr / DEV / PROD need a distinct GO.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('convention_articles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('convention_collective_id')->constrained('convention_collectives')->cascadeOnDelete();
            $t->string('source', 40);
            $t->string('source_ref', 120);          // official article identifier
            $t->string('text_ref', 120)->nullable(); // official text (base or amendment) it belongs to
            $t->string('text_title', 500)->nullable();
            $t->string('num', 120)->nullable();
            $t->string('state', 40)->nullable();
            $t->json('topics')->nullable();        // official topic tags (KALI « CALIPSO »)
            $t->json('section_path')->nullable();
            $t->date('effective_from')->nullable();
            $t->date('effective_until')->nullable();
            $t->longText('content');
            $t->string('content_hash', 64);
            $t->foreignId('sync_run_id')->nullable()->constrained('convention_sync_runs')->nullOnDelete();
            $t->timestamp('extracted_at')->nullable();
            $t->timestamps();
            $t->unique(['convention_collective_id', 'source', 'source_ref', 'content_hash'], 'conv_articles_unique');
        });

        Schema::create('convention_extractions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('convention_collective_id')->constrained('convention_collectives')->cascadeOnDelete();
            $t->foreignId('convention_article_id')->nullable()->constrained('convention_articles')->nullOnDelete();
            $t->foreignId('convention_collective_rule_id')->nullable()->constrained('convention_collective_rules')->nullOnDelete();
            $t->string('extractor', 60);
            $t->string('rule_key', 100);
            $t->text('excerpt');
            $t->decimal('confidence', 4, 3)->default(0);
            $t->string('outcome', 30);            // submitted | unchanged | held_for_review | rejected_ungrounded | rejected_invalid
            $t->json('proposal');
            $t->timestamps();
            $t->index(['convention_collective_id', 'outcome']);
        });

        Schema::create('company_convention_evidence', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->string('source', 40);
            $t->string('identifier', 20);           // SIREN / SIRET queried
            $t->json('declared_idcc');
            $t->string('activity_code', 10)->nullable();
            $t->timestamp('fetched_at');
            $t->timestamps();
            $t->unique(['company_id', 'source'], 'company_conv_evidence_unique');
        });

        Schema::create('convention_preset_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('convention_collective_id')->constrained('convention_collectives')->cascadeOnDelete();
            $t->string('category_key', 60)->default('');
            $t->date('effective_from');
            $t->json('content');
            $t->string('content_hash', 64);
            $t->timestamp('compiled_at');
            $t->timestamps();
            $t->unique(['convention_collective_id', 'category_key', 'effective_from'], 'conv_preset_snap_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('convention_preset_snapshots');
        Schema::dropIfExists('company_convention_evidence');
        Schema::dropIfExists('convention_extractions');
        Schema::dropIfExists('convention_articles');
    }
};
