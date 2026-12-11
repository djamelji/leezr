<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Billing Lot 6a — deferred payment policy (additive only).
 *
 * Platform policy : a general mode (disabled | automatic | conditional | manual — `manual` at migration : nothing is
 * widened), the conditional criteria (minimum age since the first successful payment) and the outstanding limit.
 * The limit has THREE explicit states : NULL = not configured (never read as unlimited), a number of cents (0 = no
 * new exposure at all), or the distinct `deferred_outstanding_unlimited` flag.
 *
 * Company : an individual override (inherit | allow | deny) and an optional own limit. The companies Platform had
 * authorised (`deferred_payment_allowed = true`, ADR-952) become `allow` ; their authorisation had no limit, so the
 * migration records that state EXPLICITLY (`deferred_outstanding_unlimited = true`, shown and editable in the billing
 * settings) instead of silently capping or uncapping anyone. The boolean column stays, kept in step, for one version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_billing_policies', function (Blueprint $table) {
            $table->string('deferred_payment_mode', 16)->default('manual');
            $table->unsignedInteger('deferred_min_age_days')->nullable();
            $table->unsignedBigInteger('deferred_max_outstanding_cents')->nullable();
            $table->boolean('deferred_outstanding_unlimited')->default(false);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->string('deferred_payment_override', 8)->default('inherit');
            $table->unsignedBigInteger('deferred_max_outstanding_cents')->nullable();
        });

        DB::table('companies')->where('deferred_payment_allowed', true)->update(['deferred_payment_override' => 'allow']);
        DB::table('platform_billing_policies')->update(['deferred_outstanding_unlimited' => true]);

        // the policy row is cached for 1 h (ADR-312) : without this, the old row (no deferred columns) is served until expiry
        \App\Core\Billing\PlatformBillingPolicy::clearCache();
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['deferred_payment_override', 'deferred_max_outstanding_cents']);
        });
        Schema::table('platform_billing_policies', function (Blueprint $table) {
            $table->dropColumn(['deferred_payment_mode', 'deferred_min_age_days', 'deferred_max_outstanding_cents', 'deferred_outstanding_unlimited']);
        });
    }
};
