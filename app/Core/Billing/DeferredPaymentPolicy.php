<?php

namespace App\Core\Billing;

use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Models\Company;
use App\Core\Modules\CompanyModule;
use App\Core\Modules\ModuleDependencyResolver;

/**
 * Billing Lot 6a — THE deferred-payment decision (docs/bmad/billing-lot6/01-audit-conception.md).
 *
 * « Deferred » = for a NEW spend the company decides (paid option and its paid dependencies ; plan upgrade observed
 * until the immediate settlement of 6b exists), start using it before settling, the invoice being payable at its due
 * date. Contractual renewals are never re-judged. Rules, first match wins :
 *   1. absolute blocks — never lifted by an override : billing identity incomplete, company suspended, financial freeze
 *      (no spend at all) ; an OVERDUE unpaid invoice (no deferral ; an immediate settlement stays possible) ;
 *   2. general mode `disabled` — a real switch-off, an `allow` override does not beat it ;
 *   3. individual override : `deny` → no deferral ; `allow` → skips the ordinary criteria, never the limit ;
 *   4. general mode : `manual` → deferral only through `allow` ; `automatic` → yes ; `conditional` → criteria
 *      (minimum age since the FIRST successful payment ; an unset criterion is « not configured », never a yes) ;
 *   5. the outstanding limit — the company's own, else the general one. NULL = not configured (refused, never read as
 *      unlimited), 0 = no new exposure, `deferred_outstanding_unlimited` = the explicit unlimited state.
 * Not deferred is not a refusal : a prepaid wallet covering the amount settles it immediately (as before) ; the card
 * settlement arrives with 6b.
 *
 * Outstanding (per currency — the wallet's, which every invoice of the company carries) : amount still due on open and
 * overdue invoices (payments in flight keep their invoice open, so they count until confirmed ; void excluded ; credit
 * notes credit the wallet), minus the wallet balance the invoicing will apply (only when Platform applies it, only its
 * positive part, once) ; a negative wallet adds. Projected = outstanding + the new spend, priced by the INVOICING code.
 */
final class DeferredPaymentPolicy
{
    public const MODES = ['disabled', 'automatic', 'conditional', 'manual'];

    public const OVERRIDES = ['inherit', 'allow', 'deny'];

    /** Codes that refuse ANY spend (no wallet settlement either). */
    public const HARD_BLOCKS = ['billing_identity_required', 'company_suspended', 'financial_freeze'];

    /** TTC of an amount HT, as InvoiceIssuer::finalize computes it (tax mode aware). */
    public static function ttc(Company $company, int $htCents): int
    {
        if ($htCents <= 0) {
            return 0;
        }

        return PlatformBillingPolicy::instance()->tax_mode === 'inclusive'
            ? $htCents
            : $htCents + TaxResolver::compute($htCents, TaxResolver::resolveRateBps($company));
    }

    /**
     * What activating $moduleKey would invoice NOW (TTC cents) : the module and each of its requires not active yet,
     * each priced by AddonBillingListener::pendingActivationCharge (one activation invoice per module, taxed on its own).
     */
    public static function moduleActivationExposure(Company $company, string|array $moduleKeys): int
    {
        $keys = ModuleDependencyResolver::resolve((array) $moduleKeys)['all'];
        $active = CompanyModule::where('company_id', $company->id)->whereIn('module_key', $keys)
            ->where('is_enabled_for_company', true)->pluck('module_key')->all();

        $total = 0;
        foreach (array_diff($keys, $active) as $key) {
            $total += self::ttc($company, AddonBillingListener::pendingActivationCharge($company, $key));
        }

        return $total;
    }

    /** @return array{currency:string, due_cents:int, overdue_cents:int, wallet_applied_cents:int, outstanding_cents:int} */
    public static function outstanding(Company $company): array
    {
        $wallet = CompanyWallet::where('company_id', $company->id)->first();
        $currency = $wallet?->currency ?? $company->market?->currency ?? config('billing.default_currency', 'EUR');

        $rows = Invoice::withoutGlobalScopes()->where('company_id', $company->id)->where('currency', $currency)
            ->whereIn('status', ['open', 'overdue'])->where('amount_due', '>', 0)
            ->selectRaw("status, SUM(amount_due) AS due")->groupBy('status')->pluck('due', 'status');
        $due = (int) $rows->sum();

        $balance = (int) ($wallet?->cached_balance ?? 0);
        $applied = PlatformBillingPolicy::instance()->auto_apply_wallet_credit ? max(0, $balance) : 0;
        $negative = max(0, -$balance);

        return ['currency' => $currency, 'due_cents' => $due, 'overdue_cents' => (int) ($rows['overdue'] ?? 0),
            'wallet_applied_cents' => $applied, 'outstanding_cents' => max(0, $due + $negative - $applied)];
    }

    /**
     * @return array{allowed:bool, settlement:?string, deferred:bool, reason:?string, mode:string, override:string,
     *   limit_cents:?int, unlimited:bool, outstanding:array, projected_cents:int, amount_cents:int, due_days:int}
     */
    public static function evaluate(Company $company, int $amountTtcCents): array
    {
        // Under the spend lock (execution), the policy and the company are read from the DATABASE, never from a cache :
        // the decision applies the settings committed at that moment (deterministic order, §16)
        $locked = self::holdsSpendLock($company);
        $policy = $locked ? PlatformBillingPolicy::query()->firstOrFail() : PlatformBillingPolicy::instance();
        if ($locked) {
            $company = Company::whereKey($company->id)->firstOrFail();
        }
        $mode = in_array($policy->deferred_payment_mode, self::MODES, true) ? $policy->deferred_payment_mode : 'manual';
        $override = in_array($company->deferred_payment_override, self::OVERRIDES, true) ? $company->deferred_payment_override : 'inherit';
        if ($override === 'inherit' && $company->deferred_payment_allowed) {
            $override = 'allow'; // ADR-952 boolean read as a fallback for one version (kept in step by the Platform endpoint)
        }
        $own = $company->deferred_max_outstanding_cents;
        $limit = $own ?? $policy->deferred_max_outstanding_cents;
        $unlimited = $own === null && (bool) $policy->deferred_outstanding_unlimited;
        $outstanding = self::outstanding($company);
        $projected = $outstanding['outstanding_cents'] + max(0, $amountTtcCents);

        $base = ['mode' => $mode, 'override' => $override, 'limit_cents' => $unlimited ? null : $limit, 'unlimited' => $unlimited,
            'outstanding' => $outstanding, 'projected_cents' => $projected, 'amount_cents' => max(0, $amountTtcCents),
            'due_days' => (int) ($policy->invoice_due_days ?? 30)];

        $hard = match (true) {
            BillingIdentity::missingFor($company) !== [] => 'billing_identity_required',
            $company->status === 'suspended' => 'company_suspended',
            (bool) $company->financial_freeze => 'financial_freeze',
            default => null,
        };
        if ($hard !== null) {
            return ['allowed' => false, 'settlement' => null, 'deferred' => false, 'reason' => $hard] + $base;
        }

        $reason = self::deferralRefusal($company, $mode, $override, $outstanding, $limit, $unlimited, $projected);
        if ($reason === null) {
            return ['allowed' => true, 'settlement' => 'deferred', 'deferred' => true, 'reason' => null] + $base;
        }

        // Not deferred : an immediate settlement by the prepaid wallet stays possible (the card arrives with 6b)
        $walletPays = $policy->auto_apply_wallet_credit && WalletLedger::balance($company) >= $amountTtcCents;

        return ['allowed' => $walletPays, 'settlement' => $walletPays ? 'wallet' : null, 'deferred' => false, 'reason' => $reason] + $base;
    }

    /**
     * evaluate() re-run at EXECUTION under the company's spend lock (see spendLock) : a quote or an earlier evaluation
     * never guarantees the limit is still available.
     */
    public static function authorize(Company $company, int $amountTtcCents): array
    {
        return self::evaluate(Company::whereKey($company->id)->firstOrFail(), $amountTtcCents);
    }

    /** Spend locks held by THIS process : lock name => MySQL connection id that holds it (see spendLock). */
    private static array $held = [];

    private static bool $guardRegistered = false;

    /**
     * The ONE lock serialising a company's new spends (module activation, plan change, paid subscription period, Platform
     * approval, Platform change of the company's deferral settings) : the decision, the invoice and the wallet debit of
     * one spend complete before the next is decided (docs/bmad/billing-lot6/01-audit-conception.md §14, §16).
     *
     * MySQL (DEV, PROD, recipe clones) : a NAMED lock (GET_LOCK) scoped to the DATABASE and the company — held by the
     * database session for the whole operation with NO expiry, released explicitly, or by MySQL itself when the process
     * dies. Not a row lock : no transaction is kept open across a provider call ; it does not replace the transactions
     * and row locks of the engines (acquired AFTER it). Persistent PDO connections are refused (a lock could outlive
     * its request). Lock lost (connection dropped, Laravel reconnected) : every transaction BEGUN under the lock first
     * checks that its connection still holds it — otherwise it is rolled back before any write (SpendLockLost) ; a
     * connection lost during a transaction makes it fail, never commit. Other drivers (SQLite tests) : the cache lock.
     */
    public static function spendLock(Company $company, callable $callback): mixed
    {
        if (self::holdsSpendLock($company)) {
            return $callback(); // re-entrant (e.g. an approval settling its first period, a spend intent executing)
        }
        $db = \Illuminate\Support\Facades\DB::connection();
        if ($db->getDriverName() !== 'mysql') {
            return \Illuminate\Support\Facades\Cache::lock("paid-activation:{$company->id}", 30)
                ->block(15, fn () => self::holding('cache:'.$company->id, null, $callback));
        }
        if ($db->getPdo()->getAttribute(\PDO::ATTR_PERSISTENT)) {
            throw new \LogicException('Spend lock refused on a persistent MySQL connection.');
        }
        $name = self::lockName($company);
        if ((int) $db->scalar('SELECT GET_LOCK(?, 15)', [$name]) !== 1) {
            throw new \Illuminate\Contracts\Cache\LockTimeoutException("Spend lock not acquired for company {$company->id}");
        }
        self::registerGuard();

        try {
            return self::holding($name, (int) $db->scalar('SELECT CONNECTION_ID()'), $callback);
        } finally {
            $db->scalar('SELECT RELEASE_LOCK(?)', [$name]); // on a reconnected session : 0/NULL, harmless (MySQL released it)
        }
    }

    public static function lockName(Company $company): string
    {
        $name = 'leezr:'.\Illuminate\Support\Facades\DB::connection()->getDatabaseName().':spend:'.$company->id;

        return strlen($name) <= 64 ? $name : 'leezr:spend:'.md5($name); // MySQL lock names : 64 characters max
    }

    /** True while this process holds the company's spend lock. */
    public static function holdsSpendLock(Company|int $company): bool
    {
        $id = $company instanceof Company ? $company->id : $company;
        foreach (array_keys(self::$held) as $name) {
            if ($name === 'cache:'.$id || str_ends_with($name, ':spend:'.$id)) {
                return true;
            }
        }

        return false;
    }

    private static function holding(string $name, ?int $connectionId, callable $callback): mixed
    {
        self::$held[$name] = $connectionId;
        try {
            return $callback();
        } finally {
            unset(self::$held[$name]);
        }
    }

    private static function registerGuard(): void
    {
        if (self::$guardRegistered) {
            return;
        }
        self::$guardRegistered = true;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function ($event) {
            $held = array_filter(self::$held, fn ($id) => $id !== null);
            if ($held === [] || $event->connection->transactionLevel() !== 1 || $event->connection->getName() !== \Illuminate\Support\Facades\DB::getDefaultConnection()) {
                return;
            }
            $current = (int) $event->connection->scalar('SELECT CONNECTION_ID()');
            foreach ($held as $name => $id) {
                $owner = $event->connection->scalar('SELECT IS_USED_LOCK(?)', [$name]);
                if ($id !== $current || (int) $owner !== $current) {
                    $event->connection->rollBack(); // nothing written under a lost lock
                    throw new SpendLockLost("Spend lock {$name} no longer held by this connection.");
                }
            }
        });
    }

    private static function deferralRefusal(Company $company, string $mode, string $override, array $outstanding, ?int $limit, bool $unlimited, int $projected): ?string
    {
        if (Invoice::withoutGlobalScopes()->where('company_id', $company->id)->whereIn('status', ['overdue', 'uncollectible'])->exists()) {
            return 'overdue_invoice';
        }
        if ($mode === 'disabled') {
            return 'deferred_disabled';
        }
        if ($override === 'deny') {
            return 'override_deny';
        }
        if ($override !== 'allow') {
            if ($mode === 'manual') {
                return 'manual_not_authorised';
            }
            if ($mode === 'conditional') {
                $minAge = PlatformBillingPolicy::instance()->deferred_min_age_days;
                if ($minAge === null) {
                    return 'criteria_not_configured';
                }
                $first = Payment::withoutGlobalScopes()->where('company_id', $company->id)->where('status', 'succeeded')
                    ->where('amount', '>', 0)->min('created_at');
                if ($first === null || \Carbon\Carbon::parse($first)->addDays($minAge)->isFuture()) {
                    return 'insufficient_history';
                }
            }
        }
        if ($unlimited) {
            return null;
        }
        if ($limit === null) {
            return 'limit_not_configured';
        }

        return $projected > $limit ? 'outstanding_limit' : null;
    }
}
