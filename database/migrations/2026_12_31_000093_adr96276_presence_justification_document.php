<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-962.76 (D2) — an optional supporting document to a presence incident justification (kept after the antivirus scan). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('workforce_presence_incidents') && ! Schema::hasColumn('workforce_presence_incidents', 'justification_document')) {
            Schema::table('workforce_presence_incidents', fn (Blueprint $t) => $t->json('justification_document')->nullable()->after('justification'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('workforce_presence_incidents', 'justification_document')) {
            Schema::table('workforce_presence_incidents', fn (Blueprint $t) => $t->dropColumn('justification_document'));
        }
    }
};
