<?php

namespace App\Jobs\Billing;

use App\Core\Billing\DunningEngine;
use App\Core\Billing\Invoice;
use App\Core\Billing\InvoiceAutoChargeService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * ADR-962.51 (F2e) — immediate settlement the customer consented to after saving a new payment method.
 * Unique per company (a double click or a redelivered request queues nothing more), bounded to the invoices that were
 * announced. Each invoice goes through the EXISTING engine : overdue → DunningEngine::customerAttempt (per-invoice
 * claim lock, never consumes the recovery quota — ADR-962.52, so a concurrent scheduled retry and this one never both charge) ; open →
 * InvoiceAutoChargeService::attempt (open-only guard). Paid or changed invoices are left alone. If it fails, recovery
 * simply goes on.
 */
class SettleOutstandingJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $uniqueFor = 600;

    /** @param list<int> $invoiceIds */
    public function __construct(public int $companyId, public array $invoiceIds, public int $announcedTotalCents) {}

    public function uniqueId(): string
    {
        return 'settle-outstanding:'.$this->companyId;
    }

    public function handle(): void
    {
        $results = [];
        foreach ($this->invoiceIds as $id) {
            $invoice = Invoice::withoutGlobalScopes()->where('company_id', $this->companyId)->find($id);
            if (! $invoice || $invoice->amount_due <= 0) {
                $results[$id] = 'skipped';

                continue;
            }
            $results[$id] = match ($invoice->status) {
                'overdue' => DunningEngine::customerAttempt($invoice), // ADR-962.52 — not a recovery attempt
                'open' => InvoiceAutoChargeService::attempt($invoice),
                default => 'skipped',
            };
        }

        Log::channel('billing')->info('[billing] customer settlement after new payment method', [
            'company_id' => $this->companyId, 'announced_total_cents' => $this->announcedTotalCents, 'results' => $results,
        ]);
    }
}
