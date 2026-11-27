<?php

namespace App\Modules\Workforce\Conventions;

use Illuminate\Database\Eloquent\Model;

/** ADR-916 — the presets compiled for one convention × professional category × effective date (validated provisions only). */
class ConventionPresetSnapshot extends Model
{
    protected $fillable = ['convention_collective_id', 'category_key', 'effective_from', 'content', 'content_hash', 'compiled_at'];

    protected $casts = ['content' => 'array', 'effective_from' => 'date', 'compiled_at' => 'datetime'];
}
