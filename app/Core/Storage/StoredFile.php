<?php

namespace App\Core\Storage;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-963 — one PHYSICAL file attributable to a company. Not a business document : documents, versions, generated or
 * signed files keep their own tables and point to it by (disk, path). A file referenced by several business rows is
 * one row here, counted once.
 */
class StoredFile extends Model
{
    protected $fillable = ['company_id', 'disk', 'path', 'path_hash', 'size_bytes', 'sha256', 'category', 'purpose', 'counts_quota', 'quota_exclusion',
        'temporary', 'status', 'reserved_until', 'released_at', 'source'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'counts_quota' => 'boolean', 'temporary' => 'boolean', 'reserved_until' => 'datetime', 'released_at' => 'datetime'];
    }

    public static function hashOf(string $disk, string $path): string
    {
        return hash('sha256', $disk.':'.ltrim($path, '/'));
    }
}
