<?php

namespace App\Core\Plans;

/**
 * DB-backed plan registry with in-memory cache.
 * Follows ModuleRegistry/JobdomainRegistry sync pattern.
 *
 * seedDefaults() holds hardcoded plan data for seeding.
 * sync() upserts seed data into the plans table.
 * All runtime methods read from DB via Plan model.
 *
 * ADR-101: Refactored from code-defined to DB-driven.
 * definitions() return shape stays strictly identical so all callers
 * (EntitlementResolver, PublicPlanController, validation rules) work unchanged.
 *
 * Audit F2/F10: prices are a SINGLE nominal figure in MAJOR UNITS — NOT US dollars.
 * There is one price per plan, applied as-is in each market's own currency with NO
 * FX conversion (a GB-market company pays the same NUMBER in GBP that an FR company
 * pays in EUR). This is a deliberate commercial simplification (ADR-570), not a
 * per-currency price list. The "*Dollars" method names are legacy major-unit
 * accessors kept for call-site stability, not a USD denomination.
 */
class PlanRegistry
{
    /** @var array<string, array>|null In-memory cache keyed by plan key */
    private static ?array $cache = null;

    /**
     * Hardcoded seed defaults — used by sync() only.
     * Prices are major units of the pricing currency EUR (sync() converts to cents).
     */
    public static function seedDefaults(): array
    {
        return [
            'starter' => [
                'name' => 'Starter',
                'level' => 0,
                // ADR-962.31 — factual wording (owner to validate) : every plan includes Leezr's base features and the features
                // of the company's industry ; options are sold separately on every plan. Text only : prices, limits, rights unchanged.
                'description' => 'Free plan: essential features and the business tools included',
                'price_monthly' => 0,
                'price_yearly' => 0,
                'is_popular' => false,
                'trial_days' => 0,
                'feature_labels' => [
                    'Up to 5 members',
                    'Essential features and the business tools included in your plan',
                    'Community support',
                    '1 GB storage',
                ],
                'limits' => ['members' => 5, 'storage_quota_gb' => 1],
            ],
            'pro' => [
                'name' => 'Pro',
                'level' => 10,
                'description' => 'For growing teams: unlimited members',
                'price_monthly' => 29,
                'price_yearly' => 290,
                'is_popular' => true,
                'trial_days' => 14,
                'feature_labels' => [
                    'Unlimited members',
                    'Essential features and the business tools included in your plan',
                    'Priority support',
                    '20 GB storage',
                    // ADR-962.29 (b) — « Custom roles » removed : roles are native for every plan (nothing reserves them to Pro)
                ],
                'limits' => ['members' => null, 'storage_quota_gb' => 20],
            ],
            'business' => [
                'name' => 'Business',
                'level' => 20,
                'description' => 'For larger organisations: dedicated support and more storage',
                'price_monthly' => 79,
                'price_yearly' => 790,
                'is_popular' => false,
                'trial_days' => 14,
                'feature_labels' => [
                    'Everything in Pro',
                    'Dedicated support',
                    '100 GB storage',
                    'Additional options available depending on your plan, billed separately',
                    // ADR-962.29 (b) — « Advanced analytics » removed : the analytics module is a preview, not delivered
                ],
                'limits' => ['members' => null, 'storage_quota_gb' => 100],
            ],
        ];
    }

    /**
     * Sync seed defaults to DB. Called from SystemSeeder.
     * Idempotent — safe to run multiple times.
     * Does NOT overwrite is_active (preserves admin decisions).
     */
    public static function sync(): void
    {
        // ADR-832 — a plan is ADMINISTERED (Platform › Plans edits every field, ADR-588 traces price changes) :
        // the code creates missing plans and follows its own evolutions only while Platform has not changed them.
        foreach (static::seedDefaults() as $key => $def) {
            \App\Core\System\SystemSync::reconcile('plans', Plan::class, ['key' => $key], administered: [
                'name' => $def['name'],
                'level' => $def['level'],
                'description' => $def['description'] ?? '',
                'price_monthly' => ($def['price_monthly'] ?? 0) * 100,
                'price_yearly' => ($def['price_yearly'] ?? 0) * 100,
                'is_popular' => $def['is_popular'] ?? false,
                'trial_days' => $def['trial_days'] ?? 0,
                'feature_labels' => $def['feature_labels'] ?? [],
                'limits' => $def['limits'] ?? [],
            ]);
        }

        static::clearCache();
    }

    /**
     * All plan definitions from DB, keyed by plan key.
     * Prices returned in DOLLARS for backward compatibility.
     * Cached per request.
     */
    public static function definitions(): array
    {
        if (static::$cache !== null) {
            return static::$cache;
        }

        try {
            $plans = Plan::where('is_active', true)->orderBy('level')->get();
        } catch (\Throwable) {
            // Fallback to seed defaults during migrations / before table exists
            static::$cache = static::seedDefaults();

            return static::$cache;
        }

        if ($plans->isEmpty()) {
            // No plans in DB yet — fallback to seed defaults
            static::$cache = static::seedDefaults();

            return static::$cache;
        }

        $definitions = [];

        foreach ($plans as $plan) {
            $definitions[$plan->key] = [
                'name' => $plan->name,
                'level' => $plan->level,
                'description' => $plan->description,
                'price_monthly' => $plan->priceMonthlyDollars(),
                'price_yearly' => $plan->priceYearlyDollars(),
                'is_popular' => $plan->is_popular,
                'trial_days' => $plan->trial_days ?? 0,
                'feature_labels' => $plan->feature_labels ?? [],
                'limits' => $plan->limits ?? [],
            ];
        }

        static::$cache = $definitions;

        return $definitions;
    }

    /**
     * Plan catalog for public consumption (adds 'key' to each entry).
     */
    public static function publicCatalog(): array
    {
        return collect(static::definitions())
            ->map(fn ($def, $key) => ['key' => $key, ...$def])
            ->values()
            ->all();
    }

    /**
     * Get the numeric level for a plan key (0 if unknown).
     */
    public static function level(string $planKey): int
    {
        return static::definitions()[$planKey]['level'] ?? 0;
    }

    /**
     * Compare: is the company's plan >= the required plan?
     */
    public static function meetsRequirement(string $companyPlan, string $requiredPlan): bool
    {
        return static::level($companyPlan) >= static::level($requiredPlan);
    }

    /**
     * All valid plan keys (active plans only).
     */
    public static function keys(): array
    {
        return array_keys(static::definitions());
    }

    /**
     * All plan keys including inactive plans.
     */
    public static function allKeys(): array
    {
        try {
            return Plan::pluck('key')->all();
        } catch (\Throwable) {
            return array_keys(static::seedDefaults());
        }
    }

    /**
     * Clear the in-memory cache.
     */
    public static function clearCache(): void
    {
        static::$cache = null;
    }
}
