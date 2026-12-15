<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MF-5 — canonical identity of a trade role, with explicit links to its job function and its main access. Platform
 * configuration only : no company data is read or written ; the existing functions and access roles are proposed as roles
 * by `jobdomains:roles-backfill` (links by key stay « proposed » until Platform confirms them).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jobdomain_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jobdomain_id')->constrained('jobdomains')->cascadeOnDelete();
            $table->string('key', 64);
            $table->string('kind', 16)->default('professional');
            $table->string('function_key', 64)->nullable();
            $table->string('function_link', 16)->nullable();
            $table->string('access_role_key', 64)->nullable();
            $table->string('access_link', 16)->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['jobdomain_id', 'key']);
            $table->unique(['jobdomain_id', 'function_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jobdomain_roles');
    }
};
