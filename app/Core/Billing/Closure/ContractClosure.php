<?php

namespace App\Core\Billing\Closure;

use App\Core\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P4-a — the end of a company's contract : one row per subscription ended at the end of its paid period. Its deadline
 * (recovery_until) is frozen when it opens. The state is the RECORD of what the daily run saw ; access is always decided
 * live from the deadline (ContractClosureService::phase), so a stopped scheduler can neither extend nor cut it.
 */
class ContractClosure extends Model
{
    public const RECOVERY = 'recovery';

    public const CLOSED = 'closed';

    public const REOPENED = 'reopened';

    protected $table = 'company_contract_closures';

    protected $fillable = ['company_id', 'subscription_id', 'ended_at', 'window_days', 'recovery_until', 'state', 'closed_at', 'reopened_at', 'reminders'];

    protected function casts(): array
    {
        return [
            'ended_at' => 'datetime',
            'recovery_until' => 'datetime',
            'closed_at' => 'datetime',
            'reopened_at' => 'datetime',
            'window_days' => 'integer',
            'reminders' => 'array',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function reminded(string $key): bool
    {
        return isset(($this->reminders ?? [])[$key]);
    }

    public function markReminded(string $key): void
    {
        $this->update(['reminders' => array_merge($this->reminders ?? [], [$key => now()->toIso8601String()])]);
    }
}
