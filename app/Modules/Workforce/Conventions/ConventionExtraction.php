<?php

namespace App\Modules\Workforce\Conventions;

use Illuminate\Database\Eloquent\Model;

/** ADR-916 — provenance of an extracted provision : article, exact excerpt, extractor, confidence, what became of it. */
class ConventionExtraction extends Model
{
    protected $fillable = ['convention_collective_id', 'convention_article_id', 'convention_collective_rule_id', 'extractor', 'rule_key', 'excerpt', 'confidence', 'outcome', 'proposal'];

    protected $casts = ['proposal' => 'array', 'confidence' => 'float'];
}
