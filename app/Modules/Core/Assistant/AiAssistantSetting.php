<?php

namespace App\Modules\Core\Assistant;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-872 — Workforce 6.0 phase 6 (AI assistant). */
class AiAssistantSetting extends Model
{
    use BelongsToCompany;

    protected $table = 'ai_assistant_settings';

    protected $fillable = ['company_id', 'enabled', 'monthly_request_cap', 'provider_acknowledged', 'orders_suspended', 'enabled_by', 'enabled_at'];

    protected $casts = ['enabled' => 'boolean', 'orders_suspended' => 'boolean', 'enabled_at' => 'datetime'];
}
