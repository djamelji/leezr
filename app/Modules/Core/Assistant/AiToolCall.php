<?php

namespace App\Modules\Core\Assistant;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** ADR-872 — journal of AI tool calls (assistant, MCP, standing orders): who, which tool, level, outcome. No content. */
class AiToolCall extends Model
{
    use BelongsToCompany;

    protected $table = 'ai_tool_calls';

    public $timestamps = false;

    protected $fillable = ['company_id', 'user_id', 'api_client_id', 'channel', 'request_id', 'tool', 'level', 'status', 'refusal', 'duration_ms', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];
}
