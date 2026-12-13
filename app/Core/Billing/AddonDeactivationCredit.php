<?php

namespace App\Core\Billing;

use App\Core\Models\Company;
use Carbon\CarbonImmutable;

/**
 * P3-a — what an IMMEDIATE add-on deactivation may credit, from the financial proofs only.
 *
 * The add-on line actually invoiced for the period running now (activation annexe or renewal invoice : its contractual
 * amount, never today's catalogue price), times the share of that invoice actually collected (paid ; or the wallet part of
 * an invoice not fully paid ; credit notes already issued on it deducted), times the days of that line's period still to
 * run. Nothing invoiced (trial, add-on billed later, V2 deferred), nothing collected, period over : nothing to credit.
 *
 * Before P3 the credit was prorated on activated_at + interval, already past after the first period : 0 credit from
 * the second period on, whatever was paid. The commercial rule is unchanged (immediate deactivation = prorated credit
 * to the wallet) ; only its basis is now the period and the amount actually paid.
 *
 * Idempotency : the wallet credit is keyed on the invoice line — the same paid line is never credited twice (a replay,
 * a second deactivation in the same period) ; a reactivation that is invoiced again gives a new line.
 */
final class AddonDeactivationCredit
{
    /**
     * @return array{cents: int, paid_cents: int, line_id: ?int, invoice_id: ?int, period_start: ?string, period_end: ?string, collected_ratio: float, idempotency_key: ?string}
     */
    public static function compute(Company $company, string $moduleKey): array
    {
        $none = ['cents' => 0, 'paid_cents' => 0, 'line_id' => null, 'invoice_id' => null, 'period_start' => null, 'period_end' => null,
            'collected_ratio' => 0.0, 'idempotency_key' => null];
        $now = CarbonImmutable::now();

        $line = InvoiceLine::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoices.company_id', $company->id)
            ->where('invoice_lines.type', 'addon')
            ->where('invoice_lines.module_key', $moduleKey)
            ->whereNotNull('invoices.finalized_at')
            ->whereNull('invoices.voided_at')
            ->where('invoices.status', '!=', 'void')
            ->whereRaw('COALESCE(invoice_lines.period_start, invoices.period_start) <= ?', [$now->toDateString()])
            ->whereRaw('COALESCE(invoice_lines.period_end, invoices.period_end) > ?', [$now->toDateString()])
            ->orderByDesc('invoices.finalized_at')->orderByDesc('invoice_lines.id')
            ->select('invoice_lines.*')
            ->first();
        if (! $line || (int) $line->amount <= 0) {
            return $none;
        }
        $invoice = Invoice::find($line->invoice_id);
        $start = CarbonImmutable::parse($line->period_start ?? $invoice->period_start)->startOfDay();
        $end = CarbonImmutable::parse($line->period_end ?? $invoice->period_end)->startOfDay();
        $total = (int) $start->diffInDays($end);
        $remaining = (int) $now->startOfDay()->diffInDays($end, false);
        if ($total <= 0 || $remaining <= 0) {
            return $none;
        }

        $ratio = self::collectedRatio($invoice);
        $cents = (int) round((int) $line->amount * min($remaining, $total) / $total * $ratio);

        return ['cents' => max(0, $cents), 'paid_cents' => (int) round((int) $line->amount * $ratio), 'line_id' => (int) $line->id, 'invoice_id' => (int) $invoice->id,
            'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(), 'collected_ratio' => $ratio,
            'idempotency_key' => "addon-credit-{$company->id}-{$moduleKey}-line-{$line->id}"];
    }

    /** the share of the invoice actually collected, credit notes deducted : 0..1 */
    private static function collectedRatio(Invoice $invoice): float
    {
        $amount = (int) $invoice->amount;
        if ($amount <= 0) {
            return 0.0;
        }
        $collected = $invoice->status === 'paid' ? $amount : min($amount, (int) $invoice->wallet_credit_applied);
        $credited = (int) CreditNote::where('invoice_id', $invoice->id)->whereIn('status', ['issued', 'applied'])->sum('amount'); // a draft credits nothing

        return max(0.0, min(1.0, ($collected - $credited) / $amount));
    }
}
