<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-871 (Workforce 6.0 phase 5) — public API v1 (machine identities, hashed tokens, request log, idempotency),
 * outgoing webhooks on the event bus (subscriptions, deliveries), universal connector (connections, external ids,
 * sync runs / items / conflicts, inbound events). Purely additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_clients', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name', 100);
            $t->json('scopes');
            $t->string('status', 12)->default('active');                 // active | revoked
            $t->json('allowed_ips')->nullable();
            $t->string('sensitive_reason', 300)->nullable();             // reason + legal basis for sensitive scopes
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('last_used_at')->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->timestamps();
        });

        Schema::create('api_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('api_client_id')->constrained('api_clients')->cascadeOnDelete();
            $t->char('token_hash', 64)->unique();
            $t->string('prefix', 16);                                   // shown masked: lzr_live_ab12••••
            $t->dateTime('expires_at')->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->dateTime('last_used_at')->nullable();
            $t->timestamps();
        });

        Schema::create('api_request_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('api_client_id')->nullable()->constrained('api_clients')->nullOnDelete();
            $t->string('method', 8);
            $t->string('route', 120);
            $t->json('scopes_used')->nullable();
            $t->unsignedSmallInteger('status');
            $t->unsignedInteger('duration_ms');
            $t->string('request_id', 40);
            $t->string('ip', 45)->nullable();
            $t->dateTime('created_at');
            $t->index(['company_id', 'created_at'], 'api_logs_company_time_idx');
        });

        Schema::create('api_idempotency_keys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('api_client_id')->constrained('api_clients')->cascadeOnDelete();
            $t->string('key', 100);
            $t->char('body_hash', 64);
            $t->unsignedSmallInteger('response_status')->nullable();
            $t->longText('response_body')->nullable();
            $t->dateTime('expires_at');
            $t->timestamps();
            $t->unique(['api_client_id', 'key'], 'api_idem_client_key_unique');
        });

        Schema::create('webhook_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('integration_connection_id')->nullable(); // anti-loop: never send back to its origin
            $t->string('url', 500);
            $t->json('events');
            $t->text('secret');                                          // encrypted
            $t->string('status', 12)->default('active');                 // active | paused | failing
            $t->unsignedInteger('failure_count')->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('webhook_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('webhook_subscription_id')->constrained('webhook_subscriptions')->cascadeOnDelete();
            $t->foreignId('domain_event_id')->constrained('domain_events')->cascadeOnDelete();
            $t->unsignedSmallInteger('attempt')->default(0);
            $t->string('status', 14)->default('pending');                // pending | delivered | failed | dead | blocked
            $t->unsignedSmallInteger('status_code')->nullable();
            $t->string('error', 200)->nullable();
            $t->dateTime('next_retry_at')->nullable();
            $t->dateTime('delivered_at')->nullable();
            $t->dateTime('dead_lettered_at')->nullable();
            $t->timestamps();
            $t->unique(['webhook_subscription_id', 'domain_event_id'], 'webhook_delivery_once_unique');
            $t->index(['status', 'next_retry_at'], 'webhook_delivery_retry_idx');
        });

        Schema::create('integration_connections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('provider_key', 40);                               // universal | generic_payroll | (partner keys)
            $t->string('label', 100);
            $t->string('status', 12)->default('active');                 // draft | testing | active | paused | error | revoked
            $t->text('credentials')->nullable();                         // encrypted, never returned
            $t->json('settings')->nullable();                            // mapping, export template, thresholds
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('last_success_at')->nullable();
            $t->timestamps();
        });

        Schema::create('integration_external_ids', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('integration_connection_id')->constrained('integration_connections')->cascadeOnDelete();
            $t->string('resource_type', 40);
            $t->unsignedBigInteger('resource_id');
            $t->string('external_id', 120);
            $t->string('external_version', 60)->nullable();
            $t->char('last_synced_hash', 64)->nullable();
            $t->timestamps();
            $t->unique(['integration_connection_id', 'resource_type', 'external_id'], 'integ_ext_ids_unique');
            $t->index(['integration_connection_id', 'resource_type', 'resource_id'], 'integ_ext_ids_resource_idx');
        });

        Schema::create('integration_sync_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('integration_connection_id')->constrained('integration_connections')->cascadeOnDelete();
            $t->string('flow', 40);                                      // employees.import | payroll_variables.export | …
            $t->string('trigger', 12);                                   // manual | schedule | event | webhook
            $t->string('status', 14);                                    // preview | awaiting_confirmation | running | succeeded | failed | partial
            $t->string('idempotency_key', 120)->nullable();
            $t->json('counts')->nullable();
            $t->json('plan')->nullable();                                // the previewed plan (no sensitive data)
            $t->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('finished_at')->nullable();
            $t->timestamps();
            $t->unique(['integration_connection_id', 'idempotency_key'], 'integ_runs_idem_unique');
        });

        Schema::create('integration_sync_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_sync_run_id')->constrained('integration_sync_runs')->cascadeOnDelete();
            $t->string('resource_ref', 120);
            $t->string('action', 14);                                    // create | update | skip | conflict | error | propose_exit
            $t->string('status', 12);
            $t->string('error_code', 60)->nullable();
            $t->string('message', 300)->nullable();
            $t->timestamps();
        });

        Schema::create('integration_sync_conflicts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('integration_connection_id')->constrained('integration_connections')->cascadeOnDelete();
            $t->string('resource_type', 40);
            $t->unsignedBigInteger('resource_id');
            $t->json('diff');
            $t->string('status', 12)->default('open');                   // open | resolved | dismissed
            $t->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('resolution', 20)->nullable();                    // keep_leezr | take_external
            $t->timestamps();
        });

        Schema::create('integration_inbound_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('integration_connection_id')->constrained('integration_connections')->cascadeOnDelete();
            $t->string('provider_event_id', 120);
            $t->string('type', 60);
            $t->boolean('signature_ok');
            $t->dateTime('received_at');
            $t->dateTime('processed_at')->nullable();
            $t->string('outcome', 200)->nullable();
            $t->timestamps();
            $t->unique(['integration_connection_id', 'provider_event_id'], 'integ_inbound_dedupe_unique');
        });
    }

    public function down(): void
    {
        foreach (['integration_inbound_events', 'integration_sync_conflicts', 'integration_sync_items', 'integration_sync_runs', 'integration_external_ids',
            'integration_connections', 'webhook_deliveries', 'webhook_subscriptions', 'api_idempotency_keys', 'api_request_logs', 'api_tokens', 'api_clients'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
