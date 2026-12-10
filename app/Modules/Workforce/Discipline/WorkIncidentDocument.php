<?php

namespace App\Modules\Workforce\Discipline;

use Illuminate\Database\Eloquent\Model;

/** ADR-962.79 — a piece of a professional incident (scanned, private storage ; the path is never exposed). */
class WorkIncidentDocument extends Model
{
    protected $table = 'workforce_work_incident_documents';

    protected $fillable = ['company_id', 'incident_id', 'side', 'communicable', 'path', 'name', 'mime', 'size', 'scan_engine', 'uploaded_by_user_id'];

    protected $casts = ['communicable' => 'boolean'];
}
