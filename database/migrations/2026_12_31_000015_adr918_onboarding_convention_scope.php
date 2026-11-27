<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-918 — intelligent onboarding (additive) :
 *  - the sub-sector of the company and of each establishment, within its convention (wage tables and classifications
 *    of a convention are often limited to one sub-sector : « prestations logistiques », « déménagement »…) ;
 *  - the conventions declared by the head office alone (the company-wide list mixes all establishments).
 * Clones first ; leezr / DEV / PROD need a distinct GO.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->string('convention_scope', 60)->nullable()->after('convention_confirmed_by'));
        Schema::table('workforce_establishments', fn (Blueprint $t) => $t->string('convention_scope', 60)->nullable()->after('convention_collective_id'));
        Schema::table('company_convention_evidence', fn (Blueprint $t) => $t->json('head_office_idcc')->nullable()->after('declared_idcc'));
    }

    public function down(): void
    {
        Schema::table('company_convention_evidence', fn (Blueprint $t) => $t->dropColumn('head_office_idcc'));
        Schema::table('workforce_establishments', fn (Blueprint $t) => $t->dropColumn('convention_scope'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('convention_scope'));
    }
};
