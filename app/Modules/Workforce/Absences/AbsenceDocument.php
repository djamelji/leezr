<?php

namespace App\Modules\Workforce\Absences;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Finalisation 2 (ADR-908) — a supporting document of an absence (versioned : initial, replacement, complement), reviewed. */
class AbsenceDocument extends Model
{
    use BelongsToCompany;

    protected $table = 'workforce_absence_documents';

    protected $fillable = ['company_id', 'leave_request_id', 'employee_id', 'kind', 'path', 'name', 'mime', 'size', 'engine', 'review_status', 'review_reason',
        'reviewed_by', 'reviewed_at', 'uploaded_by', 'comment'];

    protected $casts = ['size' => 'integer', 'reviewed_at' => 'datetime'];

    protected $hidden = ['path']; // never sent to a client : the file is served by an authorised endpoint only
}
