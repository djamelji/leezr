<?php

namespace App\Core\Modules;

use App\Core\Billing\CompanyAddonSubscription;
use App\Core\Billing\DeferredPaymentPolicy;
use App\Core\Billing\PaidActivationGate;
use App\Core\Billing\PlatformBillingPolicy;
use App\Core\Billing\Subscription;
use App\Core\Models\Company;
use App\Core\Modules\Pricing\ModuleQuoteCalculator;
use App\Core\Billing\CompanyEntitlements;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * P3-a — the universal module lifecycle : WHEN the engine is asked to activate or deactivate a module.
 *
 * ModuleActivationEngine and its activation reasons stay the only source of truth ; nothing is declared per module.
 * An intent (ModuleLifecycleIntent) only records what the engine will be asked to do, and when ; it is re-checked when
 * it falls due and never replayed blindly (dependents changed, price changed : it fails, with its reason).
 *
 *  - A billed add-on deactivated under the « end of period » policy keeps its access until the date it is paid for
 *    (the current subscription period : add-ons are billed with it, ADR-952). Its add-on row carries that date as
 *    deactivated_at at once, so the renewal never bills it again (and a module entitled by its add-on alone loses that
 *    entitlement at that very date, EntitlementResolver) ; modules:execute-due then ends the activation. Before P3 the
 *    activation reason was removed at once : paid, cut off.
 *  - « Immediate » policy, or nothing paid ahead : unchanged, the engine deactivates now (AddonCreditListener credits).
 *  - D-P3-2 : a chosen date, only when no module concerned is billed individually.
 *  - D-P3-3 : a scheduled activation, its monthly prices accepted when scheduled : another price at the due date = failed.
 *
 * Nothing here deletes data.
 */
final class ModuleLifecycle
{
    /** The date until which this module's add-on is paid ahead, null if it is not billed individually or nothing is paid ahead. */
    public static function paidThrough(Company $company, string $key): ?CarbonImmutable
    {
        return self::paidPeriod($company, $key)[1] ?? null;
    }

    /**
     * The period this module's add-on is paid for : [start, end], or null (not billed individually, nothing paid ahead).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public static function paidPeriod(Company $company, string $key): ?array
    {
        $addon = CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $company->id)
            ->where('module_key', $key)->whereNull('deactivated_at')->first();
        if (! $addon) {
            return null;
        }
        $sub = Subscription::withoutGlobalScopes()->where('company_id', $company->id)->where('is_current', 1)->first();
        if ($sub?->isTrialing()) {
            return null; // nothing is billed during a trial (ADR-328 S5)
        }
        if ($sub?->current_period_end && $sub->current_period_end->gt(now())) {
            $start = CarbonImmutable::instance($sub->current_period_start ?? $sub->current_period_end);

            // an add-on activated during the period is paid from its activation (ADR-952 : prorated to the period end)
            return [$addon->activated_at && $addon->activated_at->gt($start) ? CarbonImmutable::instance($addon->activated_at) : $start,
                CarbonImmutable::instance($sub->current_period_end)];
        }
        $end = $addon->periodEnd(); // no current period known : the add-on's own period (ADR-341)

        return $end && $end->gt(now()) ? [CarbonImmutable::instance($addon->activated_at), CarbonImmutable::instance($end)] : null;
    }

    public const ACTIVE = 'active';

    public const ARCHIVED = 'archived';

    public const NEVER_USED = 'never_used';

    /**
     * P3-b — the proof a module was really used : business ACTIVITY records of this company are retained (the tables the
     * module declares in config/module_history.php : periods, requests, shifts, cases… never a setting or a type, which can
     * be initialised automatically). A configuration row or an activation reason is NOT a proof. Undeclared : never.
     */
    public static function retainsData(Company $company, string $key): bool
    {
        foreach (config("module_history.activity.{$key}", []) as $table) {
            if (\Illuminate\Support\Facades\DB::table($table)->where('company_id', $company->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** P3-d — pending decisions of the module's own regularisation (config module_history.regularisation), or null */
    public static function toRegularise(Company $company, string $key): ?array
    {
        $r = config("module_history.regularisation.{$key}");
        if (! $r) {
            return null;
        }
        $count = DB::table($r['table'])->where('company_id', $company->id)->where($r['pending'])->count();

        return $count > 0 ? ['count' => $count, 'link' => $r['link'], 'permission' => $r['permission']] : null;
    }

    /** active (in use today) | archived (deactivated, its business data retained) | never_used (nothing retained) */
    public static function state(Company $company, string $key): string
    {
        if (ModuleGate::isActive($company, $key)) {
            return self::ACTIVE;
        }

        return self::retainsData($company, $key) ? self::ARCHIVED : self::NEVER_USED;
    }

    public static function pending(Company $company, string $key): ?ModuleLifecycleIntent
    {
        return ModuleLifecycleIntent::withoutGlobalScopes()->where('company_id', $company->id)
            ->where('module_key', $key)->scheduled()->latest('id')->first();
    }

    /** @return array<string, array> module_key → the pending intent's summary */
    public static function pendingFor(Company $company): array
    {
        return ModuleLifecycleIntent::withoutGlobalScopes()->where('company_id', $company->id)->scheduled()->get()
            ->mapWithKeys(fn (ModuleLifecycleIntent $i) => [$i->module_key => $i->summary()])->all();
    }

    /**
     * Deactivate now, or schedule the deactivation (end of the paid period, or a chosen date).
     *
     * @return array{success: bool, status: int, data: array}
     */
    public static function deactivate(Company $company, string $key, bool $cascade = false, ?CarbonInterface $at = null,
        ?int $userId = null, ?int $platformUserId = null): array
    {
        if ($refusal = ModuleActivationEngine::disableRefusal($company, $key, $cascade)) {
            return $refusal;
        }
        if (self::pending($company, $key)) {
            return self::refused(409, 'lifecycle_pending');
        }
        $dependents = ModuleDependencyResolver::activeDependents($company, $key);
        $paid = array_filter(array_map(fn ($k) => self::paidThrough($company, $k), array_combine([$key, ...$dependents], [$key, ...$dependents])));

        if ($at !== null) {
            if ($at->lte(now())) {
                return self::refused(422, 'date_in_past');
            }
            if ($paid !== []) {
                return self::refused(422, 'billed_follows_billing', ['modules' => array_keys($paid)]); // D-P3-2
            }

            return self::schedule($company, $key, ModuleLifecycleIntent::DEACTIVATE, ModuleLifecycleIntent::CHOSEN_DATE,
                CarbonImmutable::instance($at), $cascade, $dependents, null, $userId, $platformUserId);
        }

        $timing = PlatformBillingPolicy::instance()->addon_deactivation_timing ?? 'end_of_period';
        if ($timing === 'end_of_period' && $paid !== []) {
            return self::schedule($company, $key, ModuleLifecycleIntent::DEACTIVATE, ModuleLifecycleIntent::END_OF_PERIOD,
                max($paid), $cascade, $dependents, array_keys($paid), $userId, $platformUserId);
        }

        return ModuleActivationEngine::disable($company, $key, $cascade);
    }

    /**
     * D-P3-3 — schedule an activation. The engine's own checks run now and again at the due date ; the monthly prices of
     * the module and of its paid requirements not active yet are recorded : another price at the due date = failed.
     *
     * @return array{success: bool, status: int, data: array}
     */
    public static function scheduleActivation(Company $company, string $key, CarbonInterface $at, ?int $userId = null, ?int $platformUserId = null): array
    {
        if ($at->lte(now())) {
            return self::refused(422, 'date_in_past');
        }
        if (ModuleGate::isActive($company, $key)) {
            return self::refused(422, 'already_active');
        }
        if ($refusal = ModuleActivationEngine::enableRefusal($company, $key)) {
            return $refusal;
        }
        if (self::pending($company, $key)) {
            return self::refused(409, 'lifecycle_pending');
        }

        return self::schedule($company, $key, ModuleLifecycleIntent::ACTIVATE, ModuleLifecycleIntent::CHOSEN_DATE,
            CarbonImmutable::instance($at), false, [], null, $userId, $platformUserId, self::prices($company, $key));
    }

    /** @return array{success: bool, status: int, data: array} */
    public static function cancel(Company $company, string $key): array
    {
        $done = DB::transaction(function () use ($company, $key) {
            Company::whereKey($company->id)->lockForUpdate()->first();
            $intent = self::pending($company, $key);
            if (! $intent) {
                return null;
            }
            $intent->update(['status' => ModuleLifecycleIntent::CANCELLED, 'cancelled_at' => now()]);
            if ($intent->action === ModuleLifecycleIntent::DEACTIVATE && $intent->timing === ModuleLifecycleIntent::END_OF_PERIOD) {
                self::addonsUntil($company, [$key, ...($intent->dependents ?? [])], null); // renewed again, as before
            }

            return $intent;
        });

        return $done
            ? ['success' => true, 'status' => 200, 'data' => ['cancelled' => $done->summary(), 'modules' => ModuleCatalogReadModel::forCompany($company)]]
            : self::refused(404, 'no_pending_lifecycle');
    }

    /** @return array<string, int> status → count */
    public static function executeDue(?int $companyId = null): array
    {
        $counts = [];
        $due = ModuleLifecycleIntent::withoutGlobalScopes()->due()
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))->orderBy('effective_at')->get();
        foreach ($due as $intent) {
            $status = self::execute($intent);
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }

        return $counts;
    }

    /** Executes one due intent, re-checked : idempotent (a state already reached = executed, nothing redone). */
    public static function execute(ModuleLifecycleIntent $intent): string
    {
        $company = Company::find($intent->company_id); // the intent's own company (scheduler : no tenant context)
        if (! $company) {
            return 'missing';
        }

        try {
            return DeferredPaymentPolicy::spendLock($company, function () use ($intent, $company) {
                $intent->refresh();
                if ($intent->status !== ModuleLifecycleIntent::SCHEDULED || $intent->effective_at->gt(now())) {
                    return $intent->status;
                }

                return $intent->action === ModuleLifecycleIntent::DEACTIVATE
                    ? self::executeDeactivation($company, $intent)
                    : self::executeActivation($company, $intent);
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return 'deferred'; // a spend of this company is running : next pass
        }
    }

    private static function executeDeactivation(Company $company, ModuleLifecycleIntent $intent): string
    {
        $key = $intent->module_key;
        if (! CompanyModuleActivationReason::where('company_id', $company->id)->where('module_key', $key)
            ->where('reason', CompanyModuleActivationReason::REASON_DIRECT)->exists()) {
            return self::finish($intent, ModuleLifecycleIntent::EXECUTED); // already done
        }
        $now = ModuleDependencyResolver::activeDependents($company, $key);
        $confirmed = $intent->cascade ? ($intent->dependents ?? []) : [];
        if (array_diff($now, $confirmed) !== []) {
            return self::finish($intent, ModuleLifecycleIntent::FAILED, 'dependents_changed'); // never a cascade nobody confirmed
        }
        $result = ModuleActivationEngine::disable($company, $key, $now !== []);

        return $result['success']
            ? self::finish($intent, ModuleLifecycleIntent::EXECUTED)
            : self::finish($intent, ModuleLifecycleIntent::FAILED, $result['data']['reason'] ?? 'refused');
    }

    private static function executeActivation(Company $company, ModuleLifecycleIntent $intent): string
    {
        $key = $intent->module_key;
        if (ModuleGate::isActive($company, $key)) {
            return self::finish($intent, ModuleLifecycleIntent::EXECUTED);
        }
        try {
            $prices = self::prices($company, $key);
        } catch (\App\Core\Modules\Pricing\UndeterminedPriceException) {
            return self::finish($intent, ModuleLifecycleIntent::FAILED, 'pricing_undetermined'); // never activated at 0
        }
        if ($prices != ($intent->price_snapshot ?? [])) {
            return self::finish($intent, ModuleLifecycleIntent::FAILED, 'price_changed'); // never a consent to another price
        }
        $ttc = DeferredPaymentPolicy::moduleActivationExposure($company, $key);
        if ($ttc > 0 && ($refusal = PaidActivationGate::refusal($company, $ttc)) !== null) {
            return self::finish($intent, ModuleLifecycleIntent::FAILED, (string) ($refusal['code'] ?? 'payment_refused'));
        }
        $result = ModuleActivationEngine::enable($company, $key);

        return $result['success']
            ? self::finish($intent, ModuleLifecycleIntent::EXECUTED)
            : self::finish($intent, ModuleLifecycleIntent::FAILED, $result['data']['reason'] ?? 'refused');
    }

    /** @return array<string, int|string> the monthly price of the module and of its paid requirements not active yet (per seat : its terms) */
    private static function prices(Company $company, string $key): array
    {
        $plan = CompanyEntitlements::planKey($company);
        $prices = [];
        foreach ([$key, ...ModuleActivationEngine::collectTransitiveRequires($key)] as $k) {
            $pm = PlatformModule::where('key', $k)->first();
            if ($pm && $pm->addon_pricing !== null && ($k === $key || ! ModuleGate::isActive($company, $k))) {
                // BILL-SEAT-01 (P6) — undetermined : refused (UndeterminedPriceException), never scheduled at 0 ; a per-seat
                // price is the TERMS (included units, unit price), the count being taken on the activation date
                $price = ModuleQuoteCalculator::price($pm, $plan, $company);
                $price->monthlyOrFail($k);
                $prices[$k] = $price->isPerSeat() ? 'per_seat:'.$price->included.':'.$price->unitCents : (int) $price->monthlyCents;
            }
        }
        ksort($prices);

        return $prices;
    }

    private static function schedule(Company $company, string $key, string $action, string $timing, CarbonImmutable $at,
        bool $cascade, array $dependents, ?array $billed, ?int $userId, ?int $platformUserId, ?array $prices = null): array
    {
        if ($billed && $at->gt(now())) {
            // BILL-SEAT-01 (ruling 2026-12-17) : the seats of the contractual period are billed before the grace starts
            // (outside the transaction : the automatic charge never runs inside one, ADR-333)
            \App\Core\Billing\SeatBilling::settleBeforeGrace($company, $billed);
        }
        $intent = DB::transaction(function () use ($company, $key, $action, $timing, $at, $cascade, $dependents, $billed, $userId, $platformUserId, $prices) {
            Company::whereKey($company->id)->lockForUpdate()->first(); // one pending intent per module
            if (self::pending($company, $key)) {
                return null;
            }
            $intent = ModuleLifecycleIntent::create([
                'company_id' => $company->id, 'module_key' => $key, 'action' => $action, 'timing' => $timing,
                'effective_at' => $at, 'cascade' => $cascade, 'dependents' => $dependents, 'price_snapshot' => $prices,
                'status' => ModuleLifecycleIntent::SCHEDULED, 'requested_by_user_id' => $userId,
                'requested_by_platform_user_id' => $platformUserId,
            ]);
            if ($billed) {
                self::addonsUntil($company, $billed, $at); // not renewed ; entitlement ends at that date
            }

            return $intent;
        });
        if (! $intent) {
            return self::refused(409, 'lifecycle_pending');
        }
        Log::channel('billing')->info('Module lifecycle scheduled', ['company_id' => $company->id, 'module_key' => $key,
            'action' => $action, 'timing' => $timing, 'effective_at' => $at->toIso8601String()]);

        return ['success' => true, 'status' => 200, 'data' => ['message' => __('modules.lifecycle.scheduled_'.$action),
            'scheduled' => $intent->summary(), 'deactivated' => [], 'modules' => ModuleCatalogReadModel::forCompany($company)]];
    }

    /** the add-ons of these modules end at $until (null = renewed again : only what this lifecycle set, never a dunning suspension) */
    private static function addonsUntil(Company $company, array $keys, ?CarbonImmutable $until): void
    {
        $q = CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $company->id)->whereIn('module_key', $keys);
        $until
            ? $q->whereNull('deactivated_at')->update(['deactivated_at' => $until])
            : $q->where('deactivated_at', '>', now())->whereNull('deactivation_reason')->update(['deactivated_at' => null]);
    }

    /**
     * P3-d — a scheduled change that did not take place is never silent : the company's feature managers are told why
     * (once per intent : the entity key), and the Platform sees an alert on that company. Nothing is retried automatically.
     */
    private static function tellFailure(ModuleLifecycleIntent $intent, string $reason): void
    {
        try {
            $company = Company::find($intent->company_id);
            if (! $company) {
                return;
            }
            $name = ModuleRegistry::definitions()[$intent->module_key]->name ?? $intent->module_key;
            $managers = $company->memberships()->with('user')->get()->pluck('user')->filter()
                ->filter(fn ($u) => $u->hasCompanyPermission($company, 'modules.manage'))->values();
            $label = fn (string $l) => trans()->has("modules.lifecycle.failed_reason.{$reason}", $l) ? __("modules.lifecycle.failed_reason.{$reason}", [], $l) : __('modules.lifecycle.failed_reason.default', [], $l);
            \App\Core\Notifications\NotificationDispatcher::send('modules.lifecycle_failed', $managers, [
                'module' => $name, 'action' => __("modules.lifecycle.action.{$intent->action}"),
                'date' => $intent->effective_at?->toDateString(), 'reason' => $label(app()->getLocale()), 'link' => '/company/modules',
            ], $company, null, "module-lifecycle-failed:{$intent->id}");
            \App\Core\Alerts\PlatformAlert::updateOrCreate(['fingerprint' => \App\Core\Alerts\PlatformAlert::fingerprint('business', 'module_lifecycle_failed', 'module_lifecycle_intent', $intent->id)], [
                'source' => 'business', 'type' => 'module_lifecycle_failed', 'severity' => 'warning', 'status' => 'active', 'company_id' => $company->id,
                'title' => "Scheduled {$intent->action} of {$intent->module_key} not applied",
                'description' => "Company #{$company->id} : the scheduled {$intent->action} of {$intent->module_key} ({$intent->effective_at?->toDateString()}) did not take place ({$reason}). Nothing was changed or billed.",
                'metadata' => ['intent_id' => $intent->id, 'module_key' => $intent->module_key, 'action' => $intent->action, 'reason' => $reason],
                'target_type' => 'module_lifecycle_intent', 'target_id' => $intent->id,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[module-lifecycle] failure notice failed', ['intent_id' => $intent->id, 'error' => $e->getMessage()]);
        }
    }

    private static function finish(ModuleLifecycleIntent $intent, string $status, ?string $reason = null): string
    {
        $intent->update(['status' => $status, 'failure_reason' => $reason, 'executed_at' => now()]);
        Log::channel('billing')->{$status === ModuleLifecycleIntent::FAILED ? 'warning' : 'info'}('Module lifecycle '.$status, [
            'intent_id' => $intent->id, 'company_id' => $intent->company_id, 'module_key' => $intent->module_key,
            'action' => $intent->action, 'reason' => $reason]);
        try {
            app(\App\Core\Audit\AuditLogger::class)->logCompany($intent->company_id,
                $status === ModuleLifecycleIntent::FAILED ? \App\Core\Audit\AuditAction::MODULE_LIFECYCLE_FAILED : \App\Core\Audit\AuditAction::MODULE_LIFECYCLE_EXECUTED,
                'module', $intent->module_key, ['severity' => $status === ModuleLifecycleIntent::FAILED ? 'warning' : 'info',
                    'metadata' => ['intent_id' => $intent->id, 'action' => $intent->action, 'reason' => $reason]]);
        } catch (\Throwable $e) {
            Log::warning('[module-lifecycle] audit failed', ['intent_id' => $intent->id, 'error' => $e->getMessage()]);
        }
        if ($status === ModuleLifecycleIntent::FAILED) {
            self::tellFailure($intent, (string) $reason);
        }

        return $status;
    }

    private static function refused(int $status, string $reason, array $extra = []): array
    {
        return ['success' => false, 'status' => $status, 'data' => ['message' => __('modules.lifecycle.'.$reason), 'reason' => $reason, ...$extra]];
    }
}
