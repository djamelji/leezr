<?php

namespace App\Core\Storage;

use Illuminate\Database\Eloquent\Model;

/** ADR-963 — the canonical storage counter of one company (maintained under its own row lock). */
class CompanyStorageUsage extends Model
{
    protected $table = 'company_storage_usage';

    protected $primaryKey = 'company_id';

    public $incrementing = false;

    protected $fillable = ['company_id', 'quota_bytes', 'reserved_bytes', 'temporary_bytes', 'total_bytes', 'by_category', 'reconciled_at'];

    protected function casts(): array
    {
        return ['quota_bytes' => 'integer', 'reserved_bytes' => 'integer', 'temporary_bytes' => 'integer', 'total_bytes' => 'integer',
            'by_category' => 'array', 'reconciled_at' => 'datetime'];
    }
}
