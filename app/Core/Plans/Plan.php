<?php

namespace App\Core\Plans;

use App\Core\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    protected $fillable = [
        'key', 'name', 'description', 'level',
        'price_monthly', 'price_yearly',
        'is_popular', 'trial_days',
        'feature_labels', 'limits', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'price_monthly' => 'integer',
            'price_yearly' => 'integer',
            'is_popular' => 'boolean',
            'trial_days' => 'integer',
            'feature_labels' => 'array',
            'limits' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * ADR-588, closed at the source (billing audit lot 3, 2026-12-11) : EVERY change of a public price leaves a
     * `plan.public_price_changed` audit with the old and new prices, whatever the path (Platform, system:sync adopted
     * or evolved, a script). The contracted-price evidence rebuilds the price published on a subscription day from this
     * history, so a silent change would make it false.
     */
    protected static function booted(): void
    {
        static::updated(function (Plan $plan) {
            if (! $plan->wasChanged(['price_monthly', 'price_yearly'])) {
                return;
            }
            $original = fn (string $f) => $plan->wasChanged($f) ? (int) $plan->getOriginal($f) : (int) $plan->{$f};
            app(\App\Core\Audit\AuditLogger::class)->logPlatform('plan.public_price_changed', 'plan', (string) $plan->id, [
                'severity' => 'warning',
                'diffBefore' => ['price_monthly' => $original('price_monthly'), 'price_yearly' => $original('price_yearly')],
                'diffAfter' => ['price_monthly' => (int) $plan->price_monthly, 'price_yearly' => (int) $plan->price_yearly],
                'metadata' => ['plan_key' => $plan->key, 'note' => 'Affects new subscriptions only; existing subscribers keep their contracted price.'],
            ]);
        });
    }

    public function priceMonthlyDollars(): float
    {
        return $this->price_monthly / 100;
    }

    public function priceYearlyDollars(): float
    {
        return $this->price_yearly / 100;
    }

    public function companies(): HasMany
    {
        return $this->hasMany(Company::class, 'plan_key', 'key');
    }
}
