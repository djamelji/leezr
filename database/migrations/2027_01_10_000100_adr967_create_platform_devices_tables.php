<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-967 (DM-1A) — Device Manager foundations : machine identities that are never users. Purely additive.
 *
 * No company_id and no foreign key to a tenant table : V1 devices belong to the Platform (owner_scope = platform).
 * A Company scope will come with its own perimeter and Data Extract provider (docs/bmad/device-manager-live-cockpit).
 * Secrets are never stored : only SHA-256 / HMAC hashes. Retention : config/devices.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_devices', function (Blueprint $t) {
            $t->id();
            $t->ulid('public_id')->unique();                              // identifier shown and used on the wire
            $t->string('owner_scope', 16)->default('platform');           // platform (V1) | company (future)
            $t->string('name', 100);
            $t->string('kind', 16);                                       // web | android | embedded
            $t->string('status', 12)->default('pending');                 // pending | active | suspended | revoked
            $t->string('application_key', 60)->nullable();
            $t->json('capabilities')->nullable();                         // closed catalog, capped by the approver
            $t->unsignedBigInteger('profile_id')->nullable();             // display profile of the application (DM-4)
            $t->json('config_overrides')->nullable();
            $t->unsignedInteger('config_version')->default(1);
            $t->foreignId('approved_by')->nullable()->constrained('platform_users')->nullOnDelete();
            $t->dateTime('approved_at')->nullable();
            $t->dateTime('last_seen_at')->nullable();
            $t->string('last_ip', 45)->nullable();
            $t->string('app_version', 40)->nullable();
            $t->json('platform_info')->nullable();                        // model, OS, screen — declared by the device
            $t->string('suspend_reason', 300)->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->foreignId('revoked_by')->nullable()->constrained('platform_users')->nullOnDelete();
            $t->string('revoke_reason', 300)->nullable();
            $t->timestamps();

            $t->index(['owner_scope', 'status']);
            $t->index('last_seen_at');
        });

        Schema::create('platform_device_pairings', function (Blueprint $t) {
            $t->id();
            $t->char('device_code_hash', 64)->unique();                   // long secret kept by the device
            $t->char('user_code_hash', 64)->unique();                     // short code read on the device screen (HMAC)
            $t->string('status', 12)->default('pending');                 // pending | approved | denied | expired | consumed
            $t->dateTime('expires_at');
            $t->unsignedSmallInteger('interval')->default(5);
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->dateTime('last_polled_at')->nullable();
            $t->json('declared_info')->nullable();                        // what the device says about itself
            $t->string('request_ip', 45)->nullable();
            $t->foreignId('device_id')->nullable()->constrained('platform_devices')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('platform_users')->nullOnDelete();
            $t->dateTime('decided_at')->nullable();
            $t->timestamps();

            $t->index(['status', 'expires_at']);
        });

        Schema::create('platform_device_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('device_id')->constrained('platform_devices')->cascadeOnDelete();
            $t->string('type', 8);                                        // access | refresh
            $t->char('token_hash', 64)->unique();
            $t->string('prefix', 16);                                     // shown masked
            $t->ulid('family_id');                                        // refresh chain : reuse revokes the family
            $t->dateTime('expires_at');
            $t->dateTime('used_at')->nullable();                          // refresh tokens are single use
            $t->dateTime('revoked_at')->nullable();
            $t->dateTime('last_used_at')->nullable();
            $t->string('last_ip', 45)->nullable();
            $t->timestamps();

            $t->index(['device_id', 'type', 'revoked_at']);
            $t->index('family_id');
            $t->index('expires_at');
        });

        Schema::create('platform_device_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('device_id')->constrained('platform_devices')->cascadeOnDelete();
            $t->dateTime('started_at');
            $t->dateTime('ended_at')->nullable();
            $t->string('end_reason', 20)->nullable();                     // revoked | expired | signed_out | replaced
            $t->string('ip', 45)->nullable();
            $t->string('app_version', 40)->nullable();
            $t->timestamps();

            $t->index(['device_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_device_sessions');
        Schema::dropIfExists('platform_device_tokens');
        Schema::dropIfExists('platform_device_pairings');
        Schema::dropIfExists('platform_devices');
    }
};
