<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-963 (Lot 5 bis) — canonical storage : one row per PHYSICAL file (not per business document) and one usage
 * counter per company, kept in step under the company's usage row lock. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stored_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete(); // null : platform / not attributable
            $table->string('disk', 40);
            $table->string('path', 700);
            $table->char('path_hash', 64); // sha256(disk:path) — physical identity, indexable whatever the path length
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->char('sha256', 64)->nullable();
            $table->string('category', 30);
            $table->string('purpose', 30); // why it is stored : decides whether the quota may block it (server side only)
            $table->boolean('counts_quota')->default(true);
            $table->boolean('temporary')->default(false);
            $table->string('status', 12)->default('reserved'); // reserved | active | released
            $table->timestamp('reserved_until')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->string('source', 20)->default('upload'); // upload | backfill | recovered | system
            $table->timestamps();

            $table->unique('path_hash');
            $table->index(['company_id', 'status', 'category']);
            $table->index(['status', 'reserved_until']);
        });

        Schema::create('company_storage_usage', function (Blueprint $table) {
            $table->foreignId('company_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('quota_bytes')->default(0);     // active bytes counted against the plan quota
            $table->unsignedBigInteger('reserved_bytes')->default(0);  // quota-counted uploads in progress
            $table->unsignedBigInteger('temporary_bytes')->default(0); // active temporary files (outside the commercial quota)
            $table->unsignedBigInteger('total_bytes')->default(0);     // every active attributable byte
            $table->json('by_category')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_storage_usage');
        Schema::dropIfExists('stored_files');
    }
};
