<?php
// ADR-962.97 — MySQL concurrency recipe. Usage : DB_CONNECTION=mysql DB_DATABASE=leezr_recipe_xxx php scripts/recipes/refund-concurrency/run.php [rounds]
// Real parallel PHP processes released by a barrier, slow provider stub (no network). Exit code 1 on any FAIL.
// Orchestrates the scenarios on a dedicated fixture company (never Leezr Logistics) and checks invariants after each run.
chdir(dirname(__DIR__, 3));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Core\Billing\{Invoice, Payment, PaymentRefund, CreditNote, WalletLedger};
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;
if (DB::connection()->getDriverName() !== 'mysql' || ! str_starts_with(DB::connection()->getDatabaseName(), 'leezr_recipe_')) { exit("recipe MySQL database only\n"); }
$W = __DIR__.'/worker.php';
$company = Company::firstOrCreate(['slug' => 'recette-remboursements-conc'], ['name' => 'Recette remboursements (concurrence)', 'plan_key' => 'pro', 'status' => 'active', 'jobdomain_key' => 'logistique']);
WalletLedger::ensureWallet($company);
$n = 0;
function fixture($company, array $payments, int $invoiceAmount, int $manualNote = 0) {
    static $i = 0; $i++;
    $inv = Invoice::create(['company_id' => $company->id, 'number' => 'INV-CONC-'.uniqid(), 'status' => 'paid', 'subtotal' => $invoiceAmount, 'tax_amount' => 0, 'tax_rate_bps' => 0,
        'amount' => $invoiceAmount, 'amount_due' => 0, 'currency' => 'EUR', 'finalized_at' => now(), 'issued_at' => now(), 'paid_at' => now()]);
    $ps = array_map(fn ($amt) => Payment::create(['company_id' => $company->id, 'invoice_id' => $inv->id, 'amount' => $amt, 'currency' => 'EUR', 'status' => 'succeeded',
        'provider' => 'stripe', 'provider_payment_id' => 'pi_conc_'.uniqid()]), $payments);
    if ($manualNote) { app(\App\Core\Billing\AdminAdvancedMutationService::class)->issueCreditNote($inv, $manualNote, 'pre', false, 'pre-'.uniqid()); }
    return [$inv, $ps];
}
function race(string $W, array $jobs): array {
    $at = microtime(true) + 2.0; $procs = [];
    foreach ($jobs as $j) { $procs[] = popen('php '.escapeshellarg($W).' '.implode(' ', array_map('escapeshellarg', array_merge($j, [(string) $at]))).' 2>&1', 'r'); }
    return array_map(fn ($p) => trim(stream_get_contents($p)).(pclose($p) ? '' : ''), $procs);
}
$report = [];
$check = function (string $name, $inv, array $out, callable $ok) use (&$report) {
    $pass = $ok($inv, $out);
    $refunds = PaymentRefund::where('invoice_id', $inv->id)->get();
    $active = $refunds->whereIn('status', PaymentRefund::ACTIVE)->sum('amount');
    $notes = CreditNote::where('invoice_id', $inv->id)->sum('amount');
    $report[$name][] = $pass ? "PASS" : "FAIL"; foreach ($out as $l) { if (str_starts_with($l, "KO")) { $GLOBALS["ko"][$name][preg_replace("/\\d+/", "#", $l)] = ($GLOBALS["ko"][$name][preg_replace("/\\d+/", "#", $l)] ?? 0) + 1; } }
    if (! $pass) { echo "FAIL $name inv#{$inv->id} active=$active notes=$notes ".json_encode($out)."\n"; }
};
$ROUNDS = (int) ($argv[1] ?? 5);
for ($round = 1; $round <= $ROUNDS; $round++) {
    // S1 two refunds on the same payment (bank vs wallet), 2000 + 2000 of 3000
    [$inv, [$p]] = fixture($company, [3000], 3000);
    $out = race($W, [['refund', $p->id, 2000, 'bank-'.uniqid()], ['refund', $p->id, 2000, 'w-'.uniqid()]]);
    $check('S1 same payment bank vs wallet', $inv, $out, fn ($inv, $o) => count(array_filter($o, fn ($l) => str_starts_with($l, 'OK'))) === 1
        && PaymentRefund::where('invoice_id', $inv->id)->whereIn('status', PaymentRefund::ACTIVE)->sum('amount') <= 3000);
    // S2 two payments of the same invoice, shared invoice cap : collected 3000, manual note 1000 → headroom 2000 ; 1500 + 1500
    [$inv, [$p1, $p2]] = fixture($company, [1500, 1500], 3000, 1000);
    $out = race($W, [['refund', $p1->id, 1500, 'w-'.uniqid()], ['refund', $p2->id, 1500, 'w-'.uniqid()]]);
    $check('S2 two payments one invoice cap', $inv, $out, fn ($inv, $o) => count(array_filter($o, fn ($l) => str_starts_with($l, 'OK'))) === 1
        && CreditNote::where('invoice_id', $inv->id)->sum('amount') <= 3000);
    // S3 manual credit note concurrent with a refund : 3000 invoice, note 2000 + refund 2000
    [$inv, [$p]] = fixture($company, [3000], 3000);
    $out = race($W, [['note', $inv->id, 2000, 'n-'.uniqid()], ['refund', $p->id, 2000, 'w-'.uniqid()]]);
    $check('S3 manual note vs refund', $inv, $out, fn ($inv, $o) => count(array_filter($o, fn ($l) => str_starts_with($l, 'OK'))) === 1
        && CreditNote::where('invoice_id', $inv->id)->sum('amount') <= 3000);
    // S4 two resume workers on the same uncertain refund → one document
    [$inv, [$p]] = fixture($company, [3000], 3000);
    $r = PaymentRefund::create(['company_id' => $company->id, 'payment_id' => $p->id, 'invoice_id' => $inv->id, 'amount' => 1000, 'currency' => 'EUR', 'destination' => 'bank',
        'status' => 'requested', 'origin' => 'platform', 'provider' => 'stripe', 'idempotency_key' => 'u-'.uniqid(), 'reason_internal' => 'conc']);
    $out = race($W, [['resume', $r->id, 0, 'x'], ['resume', $r->id, 0, 'x']]);
    $check('S4 two resume workers', $inv, $out, fn ($inv, $o) => CreditNote::where('invoice_id', $inv->id)->count() === 1 && $r->fresh()->status === 'succeeded');
    // S5 webhook (Leezr id) during the admin request's provider answer → one document
    [$inv, [$p]] = fixture($company, [3000], 3000);
    $r = PaymentRefund::create(['company_id' => $company->id, 'payment_id' => $p->id, 'invoice_id' => $inv->id, 'amount' => 1200, 'currency' => 'EUR', 'destination' => 'bank',
        'status' => 'requested', 'origin' => 'platform', 'provider' => 'stripe', 'idempotency_key' => 'h-'.uniqid(), 'reason_internal' => 'conc']);
    $out = race($W, [['resume', $r->id, 0, 'x'], ['hookmeta', $p->id, $r->id, '1200']]);
    $check('S5 webhook during admin answer', $inv, $out, fn ($inv, $o) => CreditNote::where('invoice_id', $inv->id)->count() === 1
        && PaymentRefund::where('invoice_id', $inv->id)->count() === 1);
    // S6 the same dashboard refund delivered twice at once → one refund, one document
    [$inv, [$p]] = fixture($company, [3000], 3000);
    $re = 're_dash_'.uniqid();
    $out = race($W, [['hook', $p->id, $re, '700'], ['hook', $p->id, $re, '700']]);
    $check('S6 duplicate dashboard webhook', $inv, $out, fn ($inv, $o) => PaymentRefund::where('invoice_id', $inv->id)->count() === 1
        && CreditNote::where('invoice_id', $inv->id)->count() === 1 && count(array_filter($o, fn ($l) => str_starts_with($l, 'OK'))) === 2);
    // S7 two identical admin requests (double click, same key) → one refund
    [$inv, [$p]] = fixture($company, [3000], 3000);
    $k = 'w-dbl-'.uniqid();
    $out = race($W, [['refund', $p->id, 1000, $k], ['refund', $p->id, 1000, $k]]);
    $check('S7 double submit same key', $inv, $out, fn ($inv, $o) => PaymentRefund::where('invoice_id', $inv->id)->count() === 1
        && CreditNote::where('invoice_id', $inv->id)->count() === 1);
}
foreach ($report as $k => $v) { printf("%-36s %s\n", $k, implode(' ', $v)); }
foreach ($GLOBALS["ko"] ?? [] as $k => $m) { foreach ($m as $l => $c) { echo "  $k ×$c : $l
"; } }
exit(in_array('FAIL', array_merge(...array_values($report)), true) ? 1 : 0);
