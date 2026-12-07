<?php

namespace App\Core\Workforce;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-943 — the follow-up of one exit document of a departure (see ExitDocumentService) ; the files are GeneratedDocuments / vault documents. */
class ExitDocument extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_exit_documents';

    protected $fillable = ['company_id', 'employee_id', 'termination_date', 'kind', 'status', 'corrections', 'versions', 'official_member_document_id',
        'validated_by', 'validated_at', 'handover', 'payment_confirmation', 'history'];

    protected $casts = ['termination_date' => 'date', 'corrections' => 'array', 'versions' => 'array', 'handover' => 'array', 'payment_confirmation' => 'array', 'history' => 'array', 'validated_at' => 'datetime'];
}
