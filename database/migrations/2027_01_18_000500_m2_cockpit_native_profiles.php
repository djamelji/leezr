<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mission 2 (owner, real Smart TV : « une fois paramétrée la TV n'a aucun profil ») — Leezr's ready-made display
 * profiles (Command Center — Standard, Finance, Commercial, Activité, Infrastructure). A native profile is a normal
 * profile row marked by its stable key : its PRESENTATION stays editable, it can not be deleted nor renamed, and it
 * never grants an indicator. The rows are created by the application (CockpitNativeProfiles::ensure), not here.
 * Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_cockpit_profiles', function (Blueprint $t) {
            $t->string('native_key', 40)->nullable()->unique()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('platform_cockpit_profiles', function (Blueprint $t) {
            $t->dropUnique(['native_key']);
            $t->dropColumn('native_key');
        });
    }
};
