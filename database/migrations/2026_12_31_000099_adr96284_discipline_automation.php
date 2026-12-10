<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-962.84 (D6) — automatic opening of a PREPARATORY case from repeated facts : off by default ; rules (natures,
 * threshold, observation window, effective date, versioned) ; a case keeps the rule and version that opened it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_discipline_settings', function (Blueprint $t) {
            $t->boolean('automation_enabled')->default(false)->after('four_eyes');
            $t->boolean('automation_draft_warning')->default(false)->after('automation_enabled');
        });
        Schema::create('workforce_discipline_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->json('natures');
            $t->unsignedSmallInteger('threshold');
            $t->unsignedSmallInteger('window_days');
            $t->date('effective_from');
            $t->boolean('active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'active']);
        });
        Schema::table('workforce_discipline_cases', function (Blueprint $t) {
            $t->string('origin', 16)->default('manual')->after('status');
            $t->unsignedBigInteger('auto_rule_id')->nullable()->after('origin');
            $t->unsignedInteger('auto_rule_version')->nullable()->after('auto_rule_id');
            $t->unsignedBigInteger('opened_by')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('workforce_discipline_cases', function (Blueprint $t) {
            $t->dropColumn(['origin', 'auto_rule_id', 'auto_rule_version']);
        });
        Schema::dropIfExists('workforce_discipline_rules');
        Schema::table('workforce_discipline_settings', function (Blueprint $t) {
            $t->dropColumn(['automation_enabled', 'automation_draft_warning']);
        });
    }
};
