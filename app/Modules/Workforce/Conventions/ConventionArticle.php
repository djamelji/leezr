<?php

namespace App\Modules\Workforce\Conventions;

use Illuminate\Database\Eloquent\Model;

/** ADR-916 — one official article of a convention text, as published (never edited ; a new wording is a new row). */
class ConventionArticle extends Model
{
    protected $fillable = ['convention_collective_id', 'source', 'source_ref', 'text_ref', 'text_title', 'num', 'state', 'effective_from', 'effective_until',
        'content', 'content_hash', 'sync_run_id', 'extracted_at', 'topics', 'section_path'];

    protected $casts = ['topics' => 'array', 'section_path' => 'array', 'effective_from' => 'date', 'effective_until' => 'date', 'extracted_at' => 'datetime'];
}
