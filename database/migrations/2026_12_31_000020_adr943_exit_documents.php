<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-943 (ADR-937 P3) — the exit documents of a departure (work certificate, settlement receipt, France Travail
 * certificate) : ONE follow-up row per departure and kind. The files themselves are the existing documents : each version
 * is a GeneratedDocument (template + variables + PDF engine) and the official France Travail certificate a vault document
 * (MemberDocument, versioned). This row only holds the workflow : authorised corrections (reason + history), the versions,
 * the validation and the hand-over to the person — nothing is ever deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('workforce_exit_documents')) {
            return;
        }
        Schema::create('workforce_exit_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->unsignedBigInteger('employee_id');
            $t->date('termination_date');
            $t->string('kind', 40); // work_certificate | settlement_receipt | unemployment_certificate
            $t->string('status', 20)->default('open'); // open | validated | handed_over
            $t->json('corrections')->nullable(); // authorised fields, each { value, reason, by, at, history }
            $t->json('versions')->nullable();    // [{ generated_document_id, version, fingerprint, by, at, released }]
            $t->unsignedBigInteger('official_member_document_id')->nullable(); // France Travail : the official certificate (vault)
            $t->unsignedBigInteger('validated_by')->nullable();
            $t->timestamp('validated_at')->nullable();
            $t->json('handover')->nullable();    // { date, method, note, by, at }
            $t->json('history')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'employee_id', 'termination_date', 'kind'], 'wf_exit_document_unique');
            $t->index(['company_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workforce_exit_documents');
    }
};
