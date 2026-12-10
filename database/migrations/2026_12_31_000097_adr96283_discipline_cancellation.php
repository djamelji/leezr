<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-962.83 (D5b2) — the closed category of a sanction's cancellation (the explanation stays in cancel_reason). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workforce_discipline_sanctions', function (Blueprint $t) {
            $t->string('cancel_category', 32)->nullable()->after('cancelled_by');
        });
    }

    public function down(): void
    {
        Schema::table('workforce_discipline_sanctions', function (Blueprint $t) {
            $t->dropColumn('cancel_category');
        });
    }
};
