<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// MF-5 — the canonical identity of a company role : a job (poste) and its MAIN access (company role). One link per
// job. The link is descriptive and drives the DEFAULT access proposed when someone gets an account for this job ; it
// never changes the access of anyone already in the company (effective permissions stay on memberships).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_job_roles_access', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_role_id')->unique()->constrained('workforce_job_roles')->cascadeOnDelete();
            $table->foreignId('company_role_id')->constrained('company_roles')->cascadeOnDelete();
            $table->string('source', 16); // recommended (trade) | observed (most of its people) | chosen (by the company)
            $table->unsignedBigInteger('linked_by')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'company_role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_job_roles_access');
    }
};
