<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-938 — the trade's ADMINISTERED decisions on the conventions of its activities (Platform › JobDomain › Règles de
 * travail) : include / exclude, always justified, with optional relevance conditions and the official evidence seen
 * when deciding. The existing trade-wide references (`jobdomains.convention_refs`, ADR-799) are carried over as
 * trade-wide inclusions (the column is kept, untouched). Companies : the justification of a convention chosen outside
 * the proposals, and the evidence seen when confirming.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('jobdomain_convention_associations')) {
            Schema::create('jobdomain_convention_associations', function (Blueprint $t) {
                $t->id();
                $t->string('jobdomain_key', 64);
                $t->string('market_key', 10);
                $t->string('activity_code', 10)->default(''); // '' = every activity of the trade
                $t->foreignId('convention_collective_id')->constrained('convention_collectives')->cascadeOnDelete();
                $t->string('decision', 10); // include | exclude
                $t->text('justification');
                $t->json('conditions')->nullable();
                $t->json('evidence_snapshot')->nullable();
                $t->unsignedBigInteger('decided_by')->nullable();
                $t->timestamps();
                $t->unique(['jobdomain_key', 'market_key', 'activity_code', 'convention_collective_id'], 'jd_conv_assoc_unique');
                $t->index(['jobdomain_key', 'market_key'], 'jd_conv_assoc_lookup');
            });
        }
        foreach (['convention_justification' => fn (Blueprint $t) => $t->text('convention_justification')->nullable(),
            'convention_basis' => fn (Blueprint $t) => $t->json('convention_basis')->nullable()] as $col => $add) {
            if (! Schema::hasColumn('companies', $col)) {
                Schema::table('companies', $add);
            }
        }
        // carry over the trade-wide references (ADR-799)
        foreach (DB::table('jobdomains')->whereNotNull('convention_refs')->get(['key', 'convention_refs']) as $jd) {
            foreach ((array) json_decode((string) $jd->convention_refs, true) as $ref) {
                $cc = (int) ($ref['convention_collective_id'] ?? 0);
                if ($cc && ! empty($ref['market_key']) && DB::table('convention_collectives')->where('id', $cc)->exists()) {
                    DB::table('jobdomain_convention_associations')->insertOrIgnore(['jobdomain_key' => $jd->key, 'market_key' => $ref['market_key'], 'activity_code' => '',
                        'convention_collective_id' => $cc, 'decision' => 'include', 'justification' => 'Référence du métier reprise (ADR-799)', 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('jobdomain_convention_associations');
        foreach (['convention_justification', 'convention_basis'] as $col) {
            if (Schema::hasColumn('companies', $col)) {
                Schema::table('companies', fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
