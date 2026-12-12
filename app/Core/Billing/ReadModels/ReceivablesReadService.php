<?php

namespace App\Core\Billing\ReadModels;

use App\Core\Billing\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ADR-968.3 — THE canonical receivables of Billing : one financial source, several explicitly distinct indicators. Every
 * consumer (Billing Platform, Billing Company, dashboard, exports, Live Cockpit) reads it and applies its own authorization
 * perimeter (company or all) — none re-implements the formula.
 *
 * Source : the invoice's `amount_due`, the amount still owed after every payment and wallet credit IMPUTED to it (partial
 * payments decrement it ; a credit note credits the wallet and is not imputed until applied ; a refund never revives a
 * claim). Integer cents, per currency (never summed across currencies), at an explicit reference instant (UTC).
 *
 *  - outstanding  (reste à encaisser) : valid invoices (open, overdue, or uncollectible NOT written off) with amount_due > 0
 *  - not_due      (non échu)          : outstanding whose due instant has not passed (due_at ≥ as_of, or no due date)
 *  - past_due     (impayé échu)       : outstanding whose due instant has passed (due_at < as_of) — whatever the stored status :
 *                                       an `open` invoice past due counts even before the dunning scheduler marks it `overdue`
 *  - in_dunning   (en relance)        : past due AND in the automatic dunning process (status overdue) — subset of past_due
 *  - in_recovery  (en recouvrement)   : uncollectible not written off (dunning exhausted, SEPA first failure) — subset of outstanding
 *  - written_off  (passé en perte)    : uncollectible WITH its ledger write-off (Dr BAD_DEBT / Cr AR) — NOT in outstanding
 *  - aging        : past_due by whole UTC days since the due date, one bucket per claim (d0_30 … d90_plus), remaining amounts
 *  - in_flight    : part of past_due whose payment is being processed (payments.status = processing) — informative
 * Due convention : due_at is an instant (UTC) ; the claim is « échue » strictly after it. Void and draft invoices never count
 * (an invoice is `open` only once finalized — InvoiceIssuer — so the status is the issuance proof).
 */
final class ReceivablesReadService
{
    public const VALID = ['open', 'overdue', 'uncollectible'];

    public const BUCKETS = ['d0_30', 'd31_60', 'd61_90', 'd90_plus'];

    /**
     * @return array{as_of: string, currencies: array<string, array<string, mixed>>}
     */
    public function snapshot(?int $companyId = null, ?\DateTimeInterface $asOf = null): array
    {
        $asOf = CarbonImmutable::instance($asOf ?? now())->utc();
        $rows = $this->claims($companyId)->get(['id', 'company_id', 'status', 'amount_due', 'currency', 'due_at']);
        $writtenOff = $this->writtenOffIds($rows->where('status', 'uncollectible')->pluck('id')->all());
        $inFlight = $rows->isEmpty() ? collect() : DB::table('payments')->whereIn('invoice_id', $rows->pluck('id'))->where('status', 'processing')->pluck('invoice_id')->flip();

        $out = [];
        foreach ($rows as $inv) {
            $cur = strtoupper((string) $inv->currency);
            $c = $out[$cur] ??= self::empty();
            $due = (int) $inv->amount_due;
            if (isset($writtenOff[$inv->id])) {
                $c['written_off_cents'] += $due;
                $c['written_off_count']++;
                $out[$cur] = $c;

                continue;
            }
            $c['outstanding_cents'] += $due;
            $c['outstanding_count']++;
            if ($inv->status === 'uncollectible') {
                $c['in_recovery_cents'] += $due;
                $c['in_recovery_count']++;
            }
            if ($inv->due_at === null || $inv->due_at->greaterThanOrEqualTo($asOf)) {
                $c['not_due_cents'] += $due;
                $c['not_due_count']++;
            } else {
                $c['past_due_cents'] += $due;
                $c['past_due_count']++;
                $c['past_due_companies'][$inv->company_id] = true;
                if ($inv->status === 'overdue') {
                    $c['in_dunning_cents'] += $due;
                    $c['in_dunning_count']++;
                }
                if (isset($inFlight[$inv->id])) {
                    $c['in_flight_cents'] += $due;
                }
                $c['aging'][self::bucket(self::daysLate($inv->due_at, $asOf))] += $due;
            }
            $out[$cur] = $c;
        }
        ksort($out);
        foreach ($out as $cur => $c) {
            $out[$cur]['past_due_companies'] = count($c['past_due_companies']);
        }

        return ['as_of' => $asOf->toIso8601String(), 'currencies' => $out];
    }

    /** The valid claims with a remaining amount (outstanding + written off), for listings that need the rows. */
    public function claims(?int $companyId = null): Builder
    {
        // the perimeter is the caller's (company id, or all for the platform) — never the ambient company scope
        return Invoice::withoutCompanyScope()->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->whereIn('status', self::VALID)->whereNull('voided_at')->where('amount_due', '>', 0);
    }

    /** The past-due claims (impayé échu) at $asOf, optionally late by at least $minDaysLate whole days, written-off excluded. */
    public function pastDue(?int $companyId = null, ?\DateTimeInterface $asOf = null, int $minDaysLate = 0): Builder
    {
        $asOf = CarbonImmutable::instance($asOf ?? now())->utc();

        return $this->claims($companyId)->whereNotNull('due_at')->where('due_at', '<', $minDaysLate > 0 ? $asOf->subDays($minDaysLate) : $asOf)
            ->whereNotIn('id', DB::table('financial_ledger_entries')->where('entry_type', 'writeoff')->where('reference_type', 'invoice')->select('reference_id'));
    }

    /** @param list<int> $ids  @return array<int, true> */
    private function writtenOffIds(array $ids): array
    {
        return $ids === [] ? [] : DB::table('financial_ledger_entries')->where('entry_type', 'writeoff')->where('reference_type', 'invoice')
            ->whereIn('reference_id', $ids)->pluck('reference_id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    public static function daysLate(\DateTimeInterface $due, \DateTimeInterface $asOf): int
    {
        return (int) CarbonImmutable::instance($due)->utc()->startOfDay()->diffInDays(CarbonImmutable::instance($asOf)->utc()->startOfDay());
    }

    public static function bucket(int $daysLate): string
    {
        return $daysLate <= 30 ? 'd0_30' : ($daysLate <= 60 ? 'd31_60' : ($daysLate <= 90 ? 'd61_90' : 'd90_plus'));
    }

    /** @return array<string, mixed> */
    private static function empty(): array
    {
        return ['outstanding_cents' => 0, 'outstanding_count' => 0, 'not_due_cents' => 0, 'not_due_count' => 0, 'past_due_cents' => 0, 'past_due_count' => 0,
            'past_due_companies' => [], 'in_dunning_cents' => 0, 'in_dunning_count' => 0, 'in_recovery_cents' => 0, 'in_recovery_count' => 0,
            'written_off_cents' => 0, 'written_off_count' => 0, 'in_flight_cents' => 0, 'aging' => array_fill_keys(self::BUCKETS, 0)];
    }
}
