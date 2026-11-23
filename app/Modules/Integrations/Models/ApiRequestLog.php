<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-871 — Workforce 6.0 phase 5 (public API / integrations). */
class ApiRequestLog extends Model
{
    use BelongsToCompany;

    protected $table = 'api_request_logs';

    protected $fillable = ['company_id', 'api_client_id', 'method', 'route', 'scopes_used', 'status', 'duration_ms', 'request_id', 'ip', 'created_at'];

    protected $casts = ['scopes_used' => 'array', 'created_at' => 'datetime'];

    public $timestamps = false;
}
