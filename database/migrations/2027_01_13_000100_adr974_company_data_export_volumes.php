<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-974.4 (P1c-5.5) — the published files of an extraction : its data volume(s) and, when multi-volume, its index.
 * Written only by the publication transaction of the attempt that published (attempt recorded). The company is the parent
 * extraction's : a volume is never an authorisation of its own (every download goes through its extraction's checks).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_data_export_volumes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_data_export_id')->constrained('company_data_exports')->cascadeOnDelete();
            $table->unsignedInteger('attempt');
            $table->string('role', 10); // data | index
            $table->unsignedInteger('number'); // 1.. for data, 0 for the index
            $table->string('name', 40);
            $table->string('disk', 20);
            $table->string('path', 255);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->unsignedInteger('entries');
            $table->timestamps();

            $table->unique(['company_data_export_id', 'attempt', 'role', 'number'], 'cdev_export_attempt_role_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_data_export_volumes');
    }
};
