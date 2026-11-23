<?php

namespace App\Modules\Core\Assistant;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-872 — Workforce 6.0 phase 6 (AI assistant). */
class AiStandingOrder extends Model
{
    use BelongsToCompany;

    protected $table = 'ai_standing_orders';

    protected $fillable = ['company_id', 'tool', 'schedule', 'max_actions', 'status', 'created_by', 'last_run_at', 'last_count'];

    protected $casts = ['last_run_at' => 'datetime'];
}
