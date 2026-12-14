<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P4-a — end of contract and reversibility. One closure per subscription ended at the end of its paid period (reason
 * end_of_period in the subscription journal ; a non-payment suspension never opens one). The recovery deadline is FROZEN
 * when the closure opens (D-P4-1) : changing the Market's window later never shortens rights already granted.
 * Additive : nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('markets', function (Blueprint $table) {
            $table->unsignedSmallInteger('recovery_window_days')->nullable(); // null : config default (30)
        });

        // the deadline in force, on the company row already loaded by every request : the access gate costs no query for a
        // company under contract ; set when a closure opens, cleared when a valid subscription reopens it
        Schema::table('companies', function (Blueprint $table) {
            $table->timestamp('contract_recovery_until')->nullable();
        });

        Schema::create('company_contract_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('subscription_id')->unique();
            $table->timestamp('ended_at');                     // effective end of the contract
            $table->unsignedSmallInteger('window_days');       // the window granted, as it was when the closure opened
            $table->timestamp('recovery_until');               // frozen deadline
            $table->string('state', 20)->default('recovery');  // recovery | closed | reopened (recorded ; access is computed live)
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->json('reminders')->nullable();             // idempotence markers of the notifications sent
            $table->timestamps();

            $table->index(['company_id', 'state']);
            $table->index(['state', 'recovery_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_contract_closures');
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('contract_recovery_until');
        });
        Schema::table('markets', function (Blueprint $table) {
            $table->dropColumn('recovery_window_days');
        });
    }
};
