<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class IntegrationConnection extends Model
{
    use BelongsToCompany;

    protected $table = 'integration_connections';

    protected $fillable = ['company_id', 'provider_key', 'label', 'status', 'credentials', 'settings', 'created_by', 'last_success_at'];

    protected $casts = ['settings' => 'array', 'last_success_at' => 'datetime'];

    protected $hidden = ['credentials'];
}
