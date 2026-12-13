<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-967.12 (Mission 2, LC-4) — shared display profiles of the Command Center. A profile is PRESENTATION (views,
 * indicators order, rotation, animations, sounds, night, wake lock) assigned to any number of screens through
 * platform_devices.profile_id ; it never grants a metric. Additive. No platform_cockpit_goals (postponed, owner).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_cockpit_profiles', function (Blueprint $t) {
            $t->id();
            $t->ulid('public_id')->unique();
            $t->string('name', 80)->unique();
            $t->json('settings');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_cockpit_profiles');
    }
};
