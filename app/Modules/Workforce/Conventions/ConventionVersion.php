<?php

namespace App\Modules\Workforce\Conventions;

use Illuminate\Database\Eloquent\Model;

/** ADR-915 — a version or an amendment of a convention, as published by its official source (never edited after import). */
class ConventionVersion extends Model
{
    protected $fillable = ['convention_collective_id', 'kind', 'label', 'source', 'source_ref', 'source_url', 'effective_from',
        'effective_until', 'published_on', 'content_hash', 'sync_run_id'];

    protected $casts = ['effective_from' => 'date', 'effective_until' => 'date', 'published_on' => 'date'];
}
