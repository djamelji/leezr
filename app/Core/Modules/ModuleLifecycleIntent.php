<?php

namespace App\Core\Modules;

use App\Core\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * P3-a — a scheduled module activation or deactivation (see ModuleLifecycle). Modeled on PlanChangeIntent.
 */
class ModuleLifecycleIntent extends Model
{
    use BelongsToCompany;

    public const ACTIVATE = 'activate';

    public const DEACTIVATE = 'deactivate';

    public const END_OF_PERIOD = 'end_of_period';

    public const CHOSEN_DATE = 'chosen_date';

    public const SCHEDULED = 'scheduled';

    public const EXECUTED = 'executed';

    public const CANCELLED = 'cancelled';

    public const FAILED = 'failed';

    protected $fillable = [
        'company_id', 'module_key', 'action', 'timing', 'effective_at', 'cascade', 'dependents', 'price_snapshot',
        'status', 'failure_reason', 'requested_by_user_id', 'requested_by_platform_user_id', 'executed_at', 'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'effective_at' => 'datetime',
            'executed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cascade' => 'boolean',
            'dependents' => 'array',
            'price_snapshot' => 'array',
        ];
    }

    public function scopeScheduled(Builder $query): Builder
    {
        return $query->where('status', self::SCHEDULED);
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query->scheduled()->where('effective_at', '<=', now());
    }

    /** what the module page shows : the pending intent, never its content beyond what the company decided */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'timing' => $this->timing,
            'effective_at' => $this->effective_at?->toIso8601String(),
            'cascade' => $this->cascade,
            'dependents' => $this->dependents ?? [],
        ];
    }
}
