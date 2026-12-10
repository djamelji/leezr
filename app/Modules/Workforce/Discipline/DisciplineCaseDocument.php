<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Database\Eloquent\Model;

/** ADR-962.82 — a piece of a case (the notified letter, a proof of sending, a proof of receipt) : scanned, hashed, never replaced. */
class DisciplineCaseDocument extends Model
{
    protected $table = 'workforce_discipline_case_documents';

    public const UPDATED_AT = null;

    public const KINDS = ['letter', 'send_proof', 'receipt_proof', 'cancellation_letter', 'prepared_letter', 'convocation_letter'];

    protected $fillable = ['company_id', 'case_id', 'kind', 'purpose', 'origin', 'generated_document_id', 'template_code', 'template_version', 'decision_version', 'path', 'name', 'mime', 'size', 'sha256', 'scan_engine', 'uploaded_by', 'created_at'];
}
