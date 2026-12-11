<?php
// ADR-962.97 — MySQL concurrency recipe (worker). One process = one actor. Recipe databases ONLY (leezr_recipe_*).
chdir(dirname(__DIR__, 3));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Core\Billing\{Invoice, Payment, PaymentRefund, PaymentRefundService, AdminAdvancedMutationService};
use Illuminate\Support\Facades\DB;
if (DB::connection()->getDriverName() !== 'mysql' || ! str_starts_with(DB::connection()->getDatabaseName(), 'leezr_recipe_')) { fwrite(STDERR, "recipe MySQL database only\n"); exit(1); }
[$_, $op, $a, $b, $key, $at] = $argv + [null, null, null, null, null, null];
// Stub provider (no network) : slow answer to widen the race window ; same key → same provider refund (as Stripe)
app()->instance(\App\Core\Billing\Adapters\StripePaymentAdapter::class, new class extends \App\Core\Billing\Adapters\StripePaymentAdapter {
    public function __construct() {}
    public function refund(string $pi, int $amount, array $m = []): array { usleep(300000);         return ['provider_refund_id' => 're_'.md5($m['idempotency_key']), 'amount' => $amount, 'status' => 'succeeded', 'raw_response' => []]; }
});
while (microtime(true) < (float) $at) { usleep(500); }
$svc = app(PaymentRefundService::class);
try {
    $r = match ($op) {
        'refund' => $svc->request(Payment::findOrFail((int) $a), (int) $b, $key[0] === 'w' ? 'wallet' : 'bank', 'conc', null, $key),
        'note' => app(AdminAdvancedMutationService::class)->issueCreditNote(Invoice::findOrFail((int) $a), (int) $b, 'conc note', true, $key),
        'resume' => $svc->submit(PaymentRefund::findOrFail((int) $a)),
        'hook' => $svc->syncFromProvider('stripe', ['id' => $b, 'amount' => (int) $key, 'status' => 'succeeded', 'metadata' => []], Payment::findOrFail((int) $a)),
        'hookmeta' => $svc->syncFromProvider('stripe', ['id' => 're_'.md5('refund-'.$b), 'amount' => (int) $key, 'status' => 'succeeded', 'metadata' => ['leezr_refund_id' => $b]], Payment::findOrFail((int) $a)),
    };
    echo "OK $op\n";
} catch (\Throwable $e) { echo 'KO '.$op.' '.class_basename($e).': '.mb_substr($e->getMessage(), 0, 90)."\n"; }
