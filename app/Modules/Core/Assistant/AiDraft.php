<?php

namespace App\Modules\Core\Assistant;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-872 — Workforce 6.0 phase 6 (AI assistant). */
class AiDraft extends Model
{
    use BelongsToCompany;

    protected $table = 'ai_drafts';

    protected $fillable = ['company_id', 'user_id', 'tool', 'kind', 'payload', 'status', 'origin'];

    protected $casts = ['payload' => 'array'];
}
