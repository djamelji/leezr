<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-962.83 (D5b2b) — a letter PREPARED by the existing document engine is a piece of the case : the GeneratedDocument it
 * comes from, its purpose (convocation, sanction, cancellation), the template code and version, and — for a sanction
 * letter — the decision version it was written for (a changed decision makes it unusable, derived, never a flag).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_discipline_case_documents', function (Blueprint $t) {
            $t->unsignedBigInteger('generated_document_id')->nullable()->after('origin');
            $t->string('purpose', 16)->nullable()->after('kind');
            $t->string('template_code', 80)->nullable();
            $t->unsignedInteger('template_version')->nullable();
            $t->unsignedInteger('decision_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workforce_discipline_case_documents', function (Blueprint $t) {
            $t->dropColumn(['generated_document_id', 'purpose', 'template_code', 'template_version', 'decision_version']);
        });
    }
};
