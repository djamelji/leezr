<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-967.11 (Mission 2, DM-4) — the history of a device's configuration : one row per version (and one at each
 * pairing). A snapshot of what the device was given — application, capabilities, profile, overrides — plus who changed
 * it and how. Restoring a revision re-applies its PRESENTATION only (profile + overrides) under today's rights : the
 * capabilities kept here are a record, never re-granted. Additive : no existing table is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_device_config_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('device_id')->constrained('platform_devices')->cascadeOnDelete();
            $t->unsignedInteger('config_version');
            $t->string('change', 40);                                   // paired, application, capabilities, presentation, profile, restore
            $t->string('application_key', 60)->nullable();
            $t->json('capabilities')->nullable();
            $t->unsignedBigInteger('profile_id')->nullable();
            $t->json('config_overrides')->nullable();
            $t->string('actor_type', 16);                               // admin, system, device
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('restored_from')->nullable();        // the revision a restore re-applied
            $t->timestamp('created_at')->useCurrent();
            $t->index(['device_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_device_config_revisions');
    }
};
