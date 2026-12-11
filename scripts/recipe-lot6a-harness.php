<?php

/*
 * Billing Lot 6a — MySQL concurrency harness (docs/bmad/billing-lot6/01-audit-conception.md §16).
 * MARKED RECIPE CLONE ONLY (refuses any database without `_recipe_clone_identity`) ; touches the recipe company only.
 * Driven by scripts/recipe-lot6a-harness.sh, one process per actor :
 *   prep <wallet_cents> <mode> [override]  company back after an expiry (trial used), identity complete, wallet set, policy mode
 *   checkout <sleep_s>              internal checkout (FirstPeriodSettlement) ; sleeps INSIDE its transaction after the
 *                                   invoice lines are written (interruption / concurrency window)
 *   renewal <cents> <sleep_s>       a renewal-like finalisation (no spend lock) ; sleeps after locking the wallet row
 *   cap <override> <cents>          the Platform change of the company's deferral settings (controller path)
 *   decide <cents>                  the decision for a new spend now
 *   lockloss                        holds the spend lock, loses the connection, tries a financial write
 *   state <since>                   subscriptions, invoices, wallet, lock
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Core\Billing\{CompanyWallet, CompanyWalletTransaction, DeferredPaymentPolicy, Invoice, InvoiceIssuer, PlatformBillingPolicy, SpendLockLost, Subscription, WalletLedger};
use App\Core\Fields\{FieldDefinition, FieldValue};
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\{Cache, DB, Event};

$db = DB::connection()->getDatabaseName();
if (DB::table('_recipe_clone_identity')->value('database_name') !== $db) {
    fwrite(STDERR, "refused: not a marked recipe clone\n");
    exit(2);
}
$c = App\Core\Models\Company::query()->where('slug', 'recette-stockage-5bis')->firstOrFail();
$out = fn (array $a) => print(json_encode($a + ['t' => now()->format('H:i:s.v'), 'pid' => getmypid()], JSON_UNESCAPED_UNICODE)."\n");
$sleepOn = function (string $sqlPrefix, int $seconds) use ($out) {
    $done = false;
    Event::listen(QueryExecuted::class, function ($q) use (&$done, $sqlPrefix, $seconds, $out) {
        if (! $done && $seconds > 0 && str_starts_with($q->sql, $sqlPrefix)) {
            $done = true;
            $out(['window' => 'open', 'after' => $sqlPrefix]);
            sleep($seconds);
        }
    });
};

switch ($argv[1]) {
    case 'prep':
        Subscription::where('company_id', $c->id)->update(['is_current' => null]);
        Subscription::where('company_id', $c->id)->whereNotIn('status', ['expired', 'cancelled'])->update(['status' => 'expired']);
        Subscription::create(['company_id' => $c->id, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'expired', 'provider' => 'internal',
            'trial_ends_at' => now()->subMonths(2), 'current_period_start' => now()->subMonths(2), 'current_period_end' => now()->subMonth()]);
        Invoice::where('company_id', $c->id)->whereIn('status', ['open', 'overdue'])->update(['status' => 'void', 'amount_due' => 0]);
        $c->update(['plan_key' => 'starter', 'status' => 'active', 'financial_freeze' => false, 'deferred_payment_override' => $argv[4] ?? 'allow', 'deferred_payment_allowed' => ($argv[4] ?? 'allow') === 'allow', 'deferred_max_outstanding_cents' => 1000000]);
        foreach (['billing_address' => '1 rue du Port', 'billing_postal_code' => '69000', 'billing_city' => 'Lyon', 'billing_email' => 'compta@recipe.test'] as $code => $v) {
            FieldValue::updateOrCreate(['field_definition_id' => FieldDefinition::where('code', $code)->value('id'), 'model_type' => 'company', 'model_id' => $c->id], ['value' => $v]);
        }
        $ps = App\Platform\Models\PlatformSetting::instance();
        $ps->update(['billing' => array_merge($ps->billing ?? [], ['driver' => 'internal'])]);
        PlatformBillingPolicy::query()->update(['deferred_payment_mode' => $argv[3] ?? 'manual', 'deferred_outstanding_unlimited' => false,
            'deferred_max_outstanding_cents' => null, 'admin_approval_required' => false, 'auto_apply_wallet_credit' => true, 'allow_negative_wallet' => false]);
        $balance = WalletLedger::balance($c);
        $target = (int) ($argv[2] ?? 0);
        if ($balance > $target) {
            WalletLedger::debit($c, $balance - $target, 'admin_adjustment', description: 'recipe reset', actorType: 'system', idempotencyKey: 'recipe-reset-'.uniqid());
        } elseif ($balance < $target) {
            WalletLedger::credit($c, $target - $balance, 'admin_adjustment', description: 'recipe prepaid', actorType: 'system', idempotencyKey: 'recipe-prepaid-'.uniqid());
        }
        Cache::flush();
        $out(['prep' => true, 'company' => $c->id, 'wallet' => WalletLedger::balance($c->fresh()), 'marker' => now()->subSecond()->toDateTimeString()]);
        break;

    case 'checkout':
        $sleepOn('insert into `invoice_lines`', (int) ($argv[2] ?? 0));
        $r = app(App\Core\Billing\Adapters\InternalPaymentAdapter::class)->createCheckout($c, 'pro', 'monthly');
        $out(['checkout' => Subscription::find($r->subscriptionId)?->status, 'message' => $r->message]);
        break;

    case 'renewal':
        $sleepOn('select * from `company_wallets`', (int) ($argv[3] ?? 0));
        $draft = InvoiceIssuer::createDraft($c, null, now()->toDateString(), now()->addMonth()->toDateString());
        InvoiceIssuer::addLine($draft, 'adjustment', 'Recipe renewal-like finalisation', (int) $argv[2]);
        $inv = InvoiceIssuer::finalize($draft, suppressExternalSideEffects: true);
        $out(['renewal_invoice' => $inv->id, 'amount' => $inv->amount, 'wallet_applied' => $inv->wallet_credit_applied, 'amount_due' => $inv->amount_due]);
        break;

    case 'cap':
        $t = microtime(true);
        $req = Illuminate\Http\Request::create('/', 'PUT', ['override' => $argv[2], 'max_outstanding_cents' => (int) $argv[3], 'reason' => 'recipe concurrency']);
        app(App\Modules\Platform\Billing\Http\PlatformDeferredPaymentController::class)->update($req, $c->id, app(App\Core\Audit\AuditLogger::class));
        $out(['cap' => $argv[2], 'waited_s' => round(microtime(true) - $t, 1)]);
        break;

    case 'decide':
        $d = DeferredPaymentPolicy::spendLock($c, fn () => DeferredPaymentPolicy::evaluate($c, (int) $argv[2]));
        $out(['allowed' => $d['allowed'], 'settlement' => $d['settlement'], 'reason' => $d['reason']]);
        break;

    case 'lockloss':
        $marker = 'recipe-lockloss-'.getmypid();
        $res = DeferredPaymentPolicy::spendLock($c, function () use ($c, $marker) {
            $before = DB::scalar('SELECT CONNECTION_ID()');
            DB::disconnect(); // the session holding the lock is gone : MySQL released the lock
            try {
                DB::transaction(fn () => WalletLedger::credit($c, 1, 'admin_adjustment', description: $marker, actorType: 'system', idempotencyKey: $marker));

                return ['written' => true];
            } catch (SpendLockLost $e) {
                return ['refused' => class_basename($e), 'connection_before' => $before, 'connection_after' => DB::scalar('SELECT CONNECTION_ID()'), 'in_transaction' => DB::transactionLevel()];
            }
        });
        $out($res + ['marker_rows' => CompanyWalletTransaction::where('description', $marker)->count(), 'lock_free' => (int) DB::scalar('SELECT IS_FREE_LOCK(?)', [DeferredPaymentPolicy::lockName($c)])]);
        break;

    case 'state':
        $since = $argv[2];
        $subs = Subscription::where('company_id', $c->id)->where('created_at', '>=', $since)->pluck('id');
        $out([
            'current' => Subscription::where('company_id', $c->id)->where('is_current', 1)->get(['id', 'status'])->toArray(),
            'plan' => $c->fresh()->plan_key,
            'first_period_invoices' => Invoice::whereIn('subscription_id', $subs)->whereNotIn('status', ['void'])->get(['id', 'status', 'amount', 'wallet_credit_applied', 'amount_due'])->toArray(),
            'drafts' => Invoice::where('company_id', $c->id)->where('created_at', '>=', $since)->whereNull('finalized_at')->count(),
            'wallet' => WalletLedger::balance($c->fresh()),
            'wallet_debits_since' => (int) CompanyWalletTransaction::where('wallet_id', CompanyWallet::where('company_id', $c->id)->value('id'))->where('type', 'debit')->where('created_at', '>=', $since)->whereNot('description', 'recipe reset')->sum('amount'),
            'override' => $c->fresh()->deferred_payment_override,
            'lock_free' => (int) DB::scalar('SELECT IS_FREE_LOCK(?)', [DeferredPaymentPolicy::lockName($c)]),
        ]);
        break;
}
