<?php

namespace Tests\Feature;

use App\Core\Billing\AdminAdvancedMutationService;
use App\Core\Billing\Disputes\BillingDispute;
use App\Core\Billing\Disputes\BillingDisputeMovement;
use App\Core\Billing\Disputes\DisputeClaimWriteOff;
use App\Core\Billing\Invoice;
use App\Core\Billing\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ADR-971.13 — the double-loss cap is atomic. An invoice of 50.00 € : 25.00 € still due (overdue) and 30.00 € paid, then
 * lost in a dispute. Writing off the invoice remainder AND the dispute would book 55.00 € of loss on a 50.00 € invoice :
 * exactly one of the two decisions may pass, in either order and when both are taken AT THE SAME INSTANT.
 *
 * The race runs on MySQL with two real processes (pcntl) against the ephemeral test base (tests/bootstrap.php refuses any
 * other) ; its fixture lives on a second connection so the processes can see it, and is removed at the end. sqlite
 * serialises writers at the database level : there the same cap is proven in both sequential orders.
 */
class Adr971WriteOffRaceTest extends TestCase
{
    use RefreshDatabase;

    private const CONN = 'race971';

    public function test_the_double_loss_cap_holds_in_both_orders_and_under_a_real_race(): void
    {
        foreach (['dispute_first', 'invoice_first'] as $order) {
            $f = $this->fixture(DB::getDefaultConnection());
            $first = $order === 'dispute_first' ? fn () => $this->writeOffDispute($f) : fn () => $this->writeOffInvoice($f);
            $second = $order === 'dispute_first' ? fn () => $this->writeOffInvoice($f) : fn () => $this->writeOffDispute($f);
            $this->assertSame('ok', $first(), $order);
            $this->assertStringStartsWith('refused', $second(), $order);
            $this->assertLossWithinInvoice($f, DB::getDefaultConnection());
        }

        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            return; // sqlite : one writer at a time by construction — the sequential proof above is the guarantee
        }

        config(['database.connections.'.self::CONN => config('database.connections.'.DB::getDefaultConnection())]);
        $default = DB::getDefaultConnection();
        $f = $this->fixture(self::CONN);
        $dir = sys_get_temp_dir().'/adr971-race-'.Str::random(6);
        mkdir($dir);
        try {
            $startAt = microtime(true) + 1.0;
            DB::disconnect(self::CONN);
            $pids = [];
            foreach (['dispute', 'invoice'] as $who) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    DB::purge(self::CONN);
                    DB::setDefaultConnection(self::CONN);
                    usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));
                    try {
                        $r = $who === 'dispute' ? $this->writeOffDispute($f) : $this->writeOffInvoice($f);
                    } catch (\Throwable $e) {
                        $r = 'error: '.class_basename($e).' '.Str::limit($e->getMessage(), 200);
                    }
                    file_put_contents("$dir/$who", $r);
                    posix_kill(getmypid(), SIGKILL); // never run the parent's shutdown handlers
                }
                $pids[] = $pid;
            }
            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
            }
            DB::purge(self::CONN);
            DB::setDefaultConnection($default);
            $results = ['dispute' => @file_get_contents("$dir/dispute"), 'invoice' => @file_get_contents("$dir/invoice")];
            $this->assertSame([], array_filter($results, fn ($r) => $r === false || str_starts_with($r, 'error')), json_encode($results));
            $this->assertSame(1, count(array_filter($results, fn ($r) => $r === 'ok')), 'exactly one decision passes : '.json_encode($results));
            $this->assertLossWithinInvoice($f, self::CONN);
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
            DB::setDefaultConnection($default);
            $this->cleanup($f, self::CONN);
        }
    }

    /** @return array{company: int, invoice: int, dispute: int} */
    private function fixture(string $conn): array
    {
        $db = DB::connection($conn);
        $tag = Str::lower(Str::random(6));
        $company = $db->table('companies')->insertGetId(['name' => 'Race 971 '.$tag, 'slug' => 'race-971-'.$tag, 'status' => 'active', 'plan_key' => 'pro',
            'jobdomain_key' => 'logistique', 'financial_freeze' => false, 'created_at' => now(), 'updated_at' => now()]);
        $invoice = $db->table('invoices')->insertGetId(['company_id' => $company, 'number' => 'RACE-971-'.$tag, 'amount' => 5000, 'subtotal' => 5000, 'tax_amount' => 0,
            'amount_due' => 2500, 'currency' => 'EUR', 'status' => 'overdue', 'issued_at' => now()->subMonth(), 'due_at' => now()->subWeeks(2),
            'finalized_at' => now()->subMonth(), 'created_at' => now(), 'updated_at' => now()]);
        $dispute = $db->table('billing_disputes')->insertGetId(['company_id' => $company, 'invoice_id' => $invoice, 'provider_key' => 'stripe',
            'provider_dispute_id' => 'dp_race_'.$tag, 'amount' => 3000, 'currency' => 'EUR', 'status' => 'lost', 'outcome' => 'lost', 'needs_provider_check' => false,
            'opened_at' => now()->subWeek(), 'closed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $db->table('billing_dispute_movements')->insert(['company_id' => $company, 'dispute_id' => $dispute, 'provider_balance_transaction_id' => 'txn_race_'.$tag,
            'kind' => 'withdrawal', 'amount' => 3000, 'fee' => 0, 'currency' => 'EUR', 'occurred_at' => now()->subWeek(), 'created_at' => now()]);
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($conn);
        try {
            LedgerService::recordDisputeMovement(BillingDisputeMovement::withoutCompanyScope()->where('dispute_id', $dispute)->sole());
            LedgerService::syncDisputeLoss(BillingDispute::withoutCompanyScope()->findOrFail($dispute)); // 30.00 € potentially recoverable
        } finally {
            DB::setDefaultConnection($previous);
        }

        return ['company' => $company, 'invoice' => $invoice, 'dispute' => $dispute];
    }

    private function writeOffDispute(array $f): string
    {
        try {
            app(DisputeClaimWriteOff::class)->execute(BillingDispute::withoutCompanyScope()->findOrFail($f['dispute']), 1, 'Course ADR-971.13');

            return 'ok';
        } catch (\DomainException $e) {
            return 'refused: '.$e->getMessage();
        }
    }

    private function writeOffInvoice(array $f): string
    {
        try {
            app(AdminAdvancedMutationService::class)->writeOff(Invoice::withoutCompanyScope()->findOrFail($f['invoice']), 'race-971-'.$f['invoice']);

            return 'ok';
        } catch (\RuntimeException $e) {
            return 'refused: '.$e->getMessage();
        }
    }

    private function assertLossWithinInvoice(array $f, string $conn): void
    {
        $loss = (int) round((float) DB::connection($conn)->table('financial_ledger_entries')->where('company_id', $f['company'])
            ->where('account_code', 'BAD_DEBT')->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as n')->value('n'));
        $this->assertContains($loss, [2500, 3000], 'one decision only : 25.00 € (invoice) or 30.00 € (dispute), never 55.00 €');
    }

    private function cleanup(array $f, string $conn): void
    {
        $db = DB::connection($conn);
        $db->table('financial_ledger_entries')->where('company_id', $f['company'])->delete();
        $db->table('billing_dispute_events')->where('dispute_id', $f['dispute'])->delete();
        $db->table('billing_dispute_movements')->where('dispute_id', $f['dispute'])->delete();
        $db->table('billing_disputes')->where('id', $f['dispute'])->delete();
        $db->table('invoices')->where('id', $f['invoice'])->delete();
        $db->table('companies')->where('id', $f['company'])->delete();
        $db->table('platform_audit_logs')->where('target_id', (string) $f['dispute'])->where('target_type', 'billing_dispute')->delete();
        $db->table('platform_audit_logs')->where('target_id', (string) $f['invoice'])->where('target_type', 'invoice')->delete();
        DB::purge($conn);
    }
}
