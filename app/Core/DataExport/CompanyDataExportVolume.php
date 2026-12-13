<?php

namespace App\Core\DataExport;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADR-974.4 — one published file of an extraction (a data volume or the index). Never an authorisation of its own. */
class CompanyDataExportVolume extends Model
{
    public const DATA = 'data';

    public const INDEX = 'index';

    protected $fillable = ['company_data_export_id', 'attempt', 'role', 'number', 'name', 'disk', 'path', 'size_bytes', 'sha256', 'entries', 'released_at'];

    protected $hidden = ['path', 'disk']; // the storage location never leaves the server

    protected function casts(): array
    {
        return ['attempt' => 'integer', 'number' => 'integer', 'size_bytes' => 'integer', 'entries' => 'integer', 'released_at' => 'datetime'];
    }

    public function export(): BelongsTo
    {
        return $this->belongsTo(CompanyDataExport::class, 'company_data_export_id');
    }
}
