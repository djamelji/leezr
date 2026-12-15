<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// MF-5 — individual exceptions to a member's role, inside the company RBAC engine : a permission explicitly
// GRANTED or RESTRICTED for one membership, optionally from/until a date. Effective = role + active grants − active
// restrictions (a restriction always wins). Nothing here is created by any migration : existing rights are unchanged.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_permission_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained('memberships')->cascadeOnDelete();
            $table->string('permission_key', 100);
            $table->string('effect', 16); // grant | restrict
            $table->string('reason', 255)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expiry_notified_at')->nullable();
            $table->timestamps();
            $table->index(['membership_id', 'revoked_at']);
            $table->index(['company_id', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_permission_adjustments');
    }
};
