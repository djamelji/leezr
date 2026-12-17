<?php

namespace App\Core\Billing;

use App\Core\Billing\DTOs\PriceLine;
use App\Core\Billing\Listeners\AddonBillingListener;
use App\Core\Models\Company;
use App\Core\Modules\PlatformModule;
use App\Core\Modules\Pricing\ModulePrice;
use App\Core\Modules\Pricing\ModuleQuoteCalculator;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * BILL-SEAT-01 — the per-seat contract of an add-on, on the Billing V1 rails only (ADR-964.1 : no V2, no parallel engine).
 *
 *  - snapshot : what the add-on row records at activation (model, metric, included units, unit price, the quantity
 *    billed for the period) — the contractual terms, kept until the next activation (Q9) or plan change (P10) ;
 *  - recount (Q7, daily) : head-count of the day ; ABOVE the quantity already billed for the period, the added seats are
 *    billed at the unit price of the period prorated to its end (annexe + automatic charge) ; never below : a decrease
 *    waits for the renewal (Q8), no credit, no refund ;
 *  - renewal (Q8) : the renewal recounts on its date and bills the seats above the included units ; the period's
 *    high-water mark restarts from that count.
 *
 * A historical add-on row (no snapshot) is NEVER recounted nor rewritten (Q12). An undetermined count is never billed as
 * 0 : the contracted amount is kept and Platform is alerted.
 */
final class SeatBilling
{
    /** @return array<string, mixed> the per-seat columns of an add-on row for this price ([] when not per seat) */
    public static function snapshot(ModulePrice $price, ?Subscription $subscription): array
    {
        if (! $price->isPerSeat() || ! $price->isDetermined()) {
            return [];
        }

        return ['pricing_model' => 'per_seat', 'pricing_metric' => $price->metric, 'included_quantity' => $price->included,
            'unit_amount_cents' => $price->unitCents, 'billed_quantity' => $price->quantity,
            'billed_period_start' => self::periodStart($subscription)];
    }

    /** the readable proof carried by an invoice line : aggregates only, never a person */
    public static function proof(ModulePrice $price, array $extra = []): array
    {
        return ['metric' => $price->metric, 'counted' => (int) $price->quantity, 'included' => (int) $price->included,
            'unit_cents' => (int) $price->unitCents, 'at' => $price->at] + $extra;
    }

    /** The price of a contract's snapshot, counted on $at (undetermined if the metric cannot be counted). */
    public static function contractPrice(CompanyAddonSubscription $addon, Company $company, ?CarbonInterface $at = null): ModulePrice
    {
        return ModuleQuoteCalculator::perSeat($addon->pricing_metric, $addon->included_quantity, $addon->unit_amount_cents, $company,
            CarbonImmutable::instance($at ?? now()), unitIsCents: true);
    }

    public static function alertUndetermined(Company $company, string $moduleKey, string $reason, string $context): void
    {
        Log::channel('billing')->critical('[seat] price undetermined — never billed as 0', [
            'company_id' => $company->id, 'module_key' => $moduleKey, 'reason' => $reason, 'context' => $context,
        ]);
        $fingerprint = \App\Core\Alerts\PlatformAlert::fingerprint('billing_seat', 'pricing_undetermined', 'company', (int) $company->id);
        try {
            \App\Core\Alerts\PlatformAlert::create(['source' => 'billing_seat', 'type' => 'pricing_undetermined', 'severity' => 'critical',
                'status' => 'active', 'company_id' => $company->id, 'title' => 'Per-seat price undetermined: nothing billed, nothing given free',
                'description' => 'A per-seat price could not be computed ('.$reason.', '.$context.'). The activation was not recorded as free; the contracted amount, if any, was kept.',
                'metadata' => ['module_key' => $moduleKey, 'reason' => $reason, 'context' => $context],
                'target_type' => 'company', 'target_id' => $company->id, 'fingerprint' => $fingerprint]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // already open for this company
        } catch (\Throwable $e) {
            Log::channel('billing')->error('[seat] alert not recorded', ['company_id' => $company->id, 'error' => $e->getMessage()]);
        }
    }

    // ── daily recount (Q7) ──────────────────────────────────────────────────────────────────────────────────────

    /** @return array{checked: int, billed: int, skipped: int} */
    public static function recountAll(?int $companyId = null): array
    {
        $out = ['checked' => 0, 'billed' => 0, 'skipped' => 0];
        // ChatGPT 2026-12-17 : failed final recounts at a cancellation are settled first, once, at their moment
        CompanyAddonSubscription::withoutGlobalScopes()->whereNotNull('seat_settlement_due_at')
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))->orderBy('id')->get()
            ->each(function ($row) use (&$out) {
                try {
                    $out[self::settlePending($row) ? 'billed' : 'skipped']++;
                } catch (\Throwable $e) {
                    $out['skipped']++;
                    Log::channel('billing')->error('[seat] pending settlement failed — kept for the next run', [
                        'company_id' => $row->company_id, 'module_key' => $row->module_key, 'error' => $e->getMessage()]);
                }
            });
        CompanyAddonSubscription::withoutGlobalScopes()->where('pricing_model', 'per_seat')->whereNull('deactivated_at')
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))->orderBy('id')
            ->chunkById(200, function ($rows) use (&$out) {
                foreach ($rows as $row) {
                    $out['checked']++;
                    try {
                        $out[self::recount($row) ? 'billed' : 'skipped']++;
                    } catch (\Throwable $e) {
                        $out['skipped']++;
                        Log::channel('billing')->error('[seat] recount failed — nothing written for this add-on', [
                            'company_id' => $row->company_id, 'module_key' => $row->module_key, 'error' => $e->getMessage()]);
                    }
                }
            });

        return $out;
    }

    /**
     * One add-on : bills the seats added above the period's high-water mark. Idempotent (the mark is read and written
     * under the company's spend lock and the row lock, in the transaction that writes the invoice) ; never retroactive
     * (only the current, not yet ended period whose start is the mark's period) ; never during a trial.
     *
     * @return bool true when an invoice was written
     */
    public static function recount(CompanyAddonSubscription $row): bool
    {
        $company = Company::find($row->company_id);
        $subscription = Subscription::withoutGlobalScopes()->where('company_id', $row->company_id)->where('is_current', 1)->first();
        if (! $company || ! $row->isSeatContract() || ! self::inBillablePeriod($row, $subscription)) {
            return false;
        }
        if (! self::anchored($row, $subscription)) {
            self::alertUnanchored($company, $row, $subscription);

            return false;
        }

        $invoice = DeferredPaymentPolicy::spendLock($company, fn () => DB::transaction(function () use ($company, $subscription, $row) {
            $row = CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $row->id)->lockForUpdate()->first();
            if (! $row || $row->deactivated_at !== null || ! self::inBillablePeriod($row, $subscription) || ! self::anchored($row, $subscription)) {
                return null;
            }
            // round 2 (finding 2) : the paid period started after the mark (registration payment, first-period settlement,
            // end of trial, checkout, approval rewrite current_period_start) — the seats of the mark were billed with that
            // start : the mark is re-anchored on the current period, its quantity kept
            $periodStart = CarbonImmutable::instance($subscription->current_period_start)->toDateString();
            if ($row->billed_period_start->toDateString() !== $periodStart) {
                Log::channel('billing')->info('[seat] mark re-anchored on the current period', ['company_id' => $company->id,
                    'module_key' => $row->module_key, 'from' => $row->billed_period_start->toDateString(), 'to' => $periodStart]);
                $row->update(['billed_period_start' => $periodStart]);
            }
            $price = self::contractPrice($row, $company, now()->startOfDay());
            if (! $price->isDetermined()) {
                self::alertUndetermined($company, $row->module_key, (string) $price->reason, 'recount');

                return null;
            }
            $billed = (int) $row->billed_quantity;
            if ($price->quantity <= $billed) {
                return null; // a decrease or a replacement within the mark : nothing until the renewal (Q8)
            }
            $included = (int) $row->included_quantity;
            $added = max(0, $price->quantity - $included) - max(0, $billed - $included);
            $row->update(['billed_quantity' => $price->quantity, 'amount_cents' => $price->monthlyCents]);

            return self::writeSupplement($company, $subscription, $row, $added, self::proof($price, ['previously_billed' => $billed,
                'added_seats' => $added, 'period_start' => $row->billed_period_start?->toDateString()]));
        }));
        if (! $invoice) {
            return false;
        }

        self::charge($company, $subscription, $invoice, $row->module_key);

        return true;
    }

    /**
     * The supplement invoice of $added seats at the unit price of the period, prorated from $from (default today) to the
     * period end ; written in the caller's transaction. null when nothing is billable (within the included units, no day left).
     */
    private static function writeSupplement(Company $company, Subscription $subscription, CompanyAddonSubscription $row, int $added, array $proof, ?CarbonImmutable $from = null): ?Invoice
    {
        [$start, $end, $unit] = AddonBillingListener::alignedPeriod($subscription, $subscription->interval ?? 'monthly', (int) $row->unit_amount_cents, $from);
        if ($end !== CarbonImmutable::instance($subscription->current_period_end)->toDateString()) {
            throw new \LogicException('seat recount outside the current period'); // never the « full period from today » fallback
        }
        if ($added <= 0 || $unit <= 0) {
            return null; // still within the included units (or no day left) : the mark moves, nothing to bill
        }

        $main = Invoice::where('subscription_id', $subscription->id)->whereNull('parent_invoice_id')->whereNotNull('finalized_at')
            ->where('period_start', '<=', now())->where('period_end', '>=', now())->latest('finalized_at')->first();
        $invoice = $main ? InvoiceIssuer::createAnnexeDraft($main, $company, $start, $end) : InvoiceIssuer::createDraft($company, $subscription->id, $start, $end);
        $name = PlatformModule::where('key', $row->module_key)->first();
        InvoiceIssuer::addLine($invoice, 'addon', InvoiceLineDescriptor::resolve($company->market?->locale ?? 'fr-FR')->addon($name?->display_name_override ?? $name?->name ?? $row->module_key),
            $unit, $added, moduleKey: $row->module_key, periodStart: $start, periodEnd: $end, metadata: $proof);

        return InvoiceIssuer::finalize($invoice);
    }

    /** automatic charge OUTSIDE the transaction (ADR-333 / ADR-964.5) ; a refusal leaves the invoice open for recovery */
    private static function charge(Company $company, Subscription $subscription, Invoice $invoice, string $moduleKey): void
    {
        $method = CompanyPaymentProfile::where('company_id', $company->id)->where('is_default', true)->first();
        if ($method && PaymentGatewayManager::adapterFor($method->provider_key)) {
            InvoiceAutoChargeService::attempt($invoice, $subscription, recoveryOnRefusal: false);
        }
        Log::channel('billing')->info('[seat] supplement invoiced', ['company_id' => $company->id, 'module_key' => $moduleKey, 'invoice_id' => $invoice->id]);
    }

    /**
     * ChatGPT 2026-12-17 — settles a failed final recount (durable marker seat_settlement_due_at / _quantity) at the
     * cancellation's moment : the head-count of that moment above the mark, prorated from that day to the period end.
     * Exactly once : the marker is cleared in the transaction that writes the invoice and moves the mark. When the period
     * of the cancellation is over (renewed since) or the count of that moment is unknown, nothing is billed automatically :
     * the marker and the Platform alert stay for a manual decision (never an unconsented bill).
     *
     * @return bool true when an invoice was written
     */
    public static function settlePending(CompanyAddonSubscription $row): bool
    {
        $company = Company::find($row->company_id);
        $subscription = Subscription::withoutGlobalScopes()->where('company_id', $row->company_id)->where('is_current', 1)->first();
        if (! $company || ! $subscription || $row->seat_settlement_due_at === null || $row->seat_settlement_quantity === null || ! $row->isSeatContract()) {
            return false;
        }
        $outcome = DeferredPaymentPolicy::spendLock($company, fn () => DB::transaction(function () use ($company, $subscription, $row) {
            $row = CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $company->id)->where('id', $row->id)->lockForUpdate()->first();
            $at = $row?->seat_settlement_due_at ? CarbonImmutable::instance($row->seat_settlement_due_at) : null;
            if (! $row || ! $at || $row->seat_settlement_quantity === null) {
                return ['settled' => false, 'invoice' => null];
            }
            $day = $at->startOfDay();
            $inPeriod = $subscription->status === 'active' && $subscription->current_period_start && $subscription->current_period_end
                && ! CarbonImmutable::instance($subscription->current_period_start)->startOfDay()->gt($day)
                && CarbonImmutable::instance($subscription->current_period_end)->startOfDay()->gt($day)
                && $row->billed_period_start !== null && ! $row->billed_period_start->startOfDay()->gt($day);
            if (! $inPeriod) {
                return ['settled' => false, 'invoice' => null]; // its period is over : manual decision (marker and alert stay)
            }
            $quantity = (int) $row->seat_settlement_quantity;
            $billed = (int) $row->billed_quantity;
            $included = (int) $row->included_quantity;
            $invoice = null;
            if ($quantity > $billed) {
                $added = max(0, $quantity - $included) - max(0, $billed - $included);
                $row->update(['billed_quantity' => $quantity, 'amount_cents' => max(0, $quantity - $included) * (int) $row->unit_amount_cents]);
                $invoice = self::writeSupplement($company, $subscription, $row, $added, ['metric' => $row->pricing_metric, 'counted' => $quantity,
                    'included' => $included, 'unit_cents' => (int) $row->unit_amount_cents, 'at' => $day->toDateString(), 'previously_billed' => $billed,
                    'added_seats' => $added, 'period_start' => $row->billed_period_start?->toDateString(), 'settled_cancellation_at' => $at->toIso8601String()], $day);
            }
            $row->update(['seat_settlement_due_at' => null, 'seat_settlement_quantity' => null]);

            return ['settled' => true, 'invoice' => $invoice];
        }));
        if (! $outcome['settled']) {
            return false;
        }
        \App\Core\Alerts\PlatformAlert::where('fingerprint', self::finalRecountFingerprint($row))->whereIn('status', ['active', 'acknowledged'])->get()->each->resolve();
        if ($outcome['invoice']) {
            self::charge($company, $subscription, $outcome['invoice'], $row->module_key);
        }
        Log::channel('billing')->info('[seat] failed final recount settled', ['company_id' => $company->id, 'module_key' => $row->module_key,
            'invoice_id' => $outcome['invoice']?->id]);

        return $outcome['invoice'] !== null;
    }

    private static function finalRecountFingerprint(CompanyAddonSubscription $row): string
    {
        return \App\Core\Alerts\PlatformAlert::fingerprint('billing_seat', 'seat_final_recount_failed', 'company_addon_subscription', (int) $row->id);
    }

    /**
     * Ruling 2026-12-17 (cancellation-day edge) — the final recount of the contractual period, run when a cancellation
     * is recorded and BEFORE the add-on enters its non-billable grace : the seats present now (added during the
     * contractual period, even earlier the same day) are billed under the accepted terms, prorated to the period end ;
     * a seat added afterwards, in grace, never is (the row is no longer recounted). Same guards and idempotence as the
     * daily recount ; never throws (a cancellation is never blocked by billing).
     *
     * @param  list<string>  $moduleKeys
     */
    public static function settleBeforeGrace(Company $company, array $moduleKeys): void
    {
        $rows = CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $company->id)->whereIn('module_key', $moduleKeys)
            ->where('pricing_model', 'per_seat')->whereNull('deactivated_at')->get();
        foreach ($rows as $row) {
            $at = CarbonImmutable::now();
            // the head-count of THIS moment, kept for a later settlement if the recount fails (a seat added afterwards is
            // in grace and must never be billed — ChatGPT 2026-12-17)
            $count = null;
            try {
                $price = self::contractPrice($row, $company, $at->startOfDay());
                $count = $price->isDetermined() ? (int) $price->quantity : null;
                self::recount($row);
            } catch (\Throwable $e) {
                // never silent, never lost : a durable marker the daily recount settles once, and a Platform alert (same
                // channel as seat_unanchored) ; the cancellation itself goes on
                Log::channel('billing')->critical('[seat] final recount before grace failed — pending settlement recorded', [
                    'company_id' => $company->id, 'module_key' => $row->module_key, 'counted' => $count, 'error' => $e->getMessage()]);
                try {
                    $row->update(['seat_settlement_due_at' => $at, 'seat_settlement_quantity' => $count]);
                    \App\Core\Alerts\PlatformAlert::updateOrCreate(['fingerprint' => self::finalRecountFingerprint($row)], [
                        'source' => 'billing_seat', 'type' => 'seat_final_recount_failed', 'severity' => 'critical', 'status' => 'active', 'resolved_at' => null,
                        'company_id' => $company->id, 'title' => 'Per-seat final recount failed at cancellation',
                        'description' => 'The final recount of '.$row->module_key.' before its grace failed. The daily recount settles it at the cancellation moment'
                            .($count === null ? ' — the head-count of that moment is unknown: manual decision required.' : '.'),
                        'metadata' => ['module_key' => $row->module_key, 'due_at' => $at->toIso8601String(), 'counted' => $count,
                            'billed_quantity' => (int) $row->billed_quantity, 'error' => mb_substr($e->getMessage(), 0, 500)],
                        'target_type' => 'company_addon_subscription', 'target_id' => $row->id]);
                } catch (\Throwable $marker) {
                    Log::channel('billing')->error('[seat] pending settlement not recorded', ['company_id' => $company->id, 'error' => $marker->getMessage()]);
                }
            }
        }
    }

    /**
     * The subscription's current, active period, compared by DATE (round 2, finding 1) : the period's last day (end date ≤
     * today, whatever the time of day of the end) belongs to the renewal, never to the recount ; no trial, no period not
     * started yet.
     */
    private static function inBillablePeriod(CompanyAddonSubscription $row, ?Subscription $subscription): bool
    {
        if (! $subscription || $subscription->status !== 'active' || ! $subscription->current_period_start || ! $subscription->current_period_end) {
            return false;
        }
        $today = CarbonImmutable::now()->startOfDay();

        return CarbonImmutable::instance($subscription->current_period_end)->startOfDay()->gt($today)
            && ! CarbonImmutable::instance($subscription->current_period_start)->startOfDay()->gt($today);
    }

    /** the mark belongs to the current period or to an earlier start of it (re-anchored) — never to a later or no date */
    private static function anchored(CompanyAddonSubscription $row, Subscription $subscription): bool
    {
        return $row->billed_period_start !== null
            && ! $row->billed_period_start->startOfDay()->gt(CarbonImmutable::instance($subscription->current_period_start)->startOfDay());
    }

    private static function alertUnanchored(Company $company, CompanyAddonSubscription $row, Subscription $subscription): void
    {
        Log::channel('billing')->critical('[seat] contract not anchored on the current period — not recounted', [
            'company_id' => $company->id, 'module_key' => $row->module_key, 'billed_period_start' => $row->billed_period_start?->toDateString(),
            'current_period_start' => $subscription->current_period_start?->toDateString()]);
        try {
            \App\Core\Alerts\PlatformAlert::create(['source' => 'billing_seat', 'type' => 'seat_unanchored', 'severity' => 'critical',
                'status' => 'active', 'company_id' => $company->id, 'title' => 'Per-seat contract not anchored: daily recount stopped',
                'description' => 'The per-seat mark of '.$row->module_key.' does not belong to the current period: added seats are not billed until it is fixed.',
                'metadata' => ['module_key' => $row->module_key, 'billed_period_start' => $row->billed_period_start?->toDateString()],
                'target_type' => 'company', 'target_id' => $company->id,
                'fingerprint' => \App\Core\Alerts\PlatformAlert::fingerprint('billing_seat', 'seat_unanchored', 'company', (int) $company->id)]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // already open for this company
        } catch (\Throwable $e) {
            Log::channel('billing')->error('[seat] alert not recorded', ['company_id' => $company->id, 'error' => $e->getMessage()]);
        }
    }

    private static function periodStart(?Subscription $subscription): string
    {
        return ($subscription?->current_period_start && $subscription->current_period_end?->gt(now()) && ! $subscription->current_period_start->gt(now())
            ? CarbonImmutable::instance($subscription->current_period_start) : CarbonImmutable::now())->toDateString();
    }

    // ── renewal (Q8) ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The renewal line of a per-seat contract, counted on $at : seats above the included units × the unit price of the
     * period ; null when nothing is above the included units. Undetermined : the contracted amount (last determined),
     * never 0. Pure — never writes (RenewalQuote is read by projections).
     */
    public static function renewalLine(CompanyAddonSubscription $addon, Company $company, string $interval, string $description, ?CarbonInterface $at = null): ?PriceLine
    {
        $price = self::contractPrice($addon, $company, $at);
        if (! $price->isDetermined()) {
            Log::channel('billing')->critical('[seat] renewal count undetermined — contracted amount kept, never 0', [
                'company_id' => $company->id, 'module_key' => $addon->module_key, 'reason' => $price->reason]);

            return new PriceLine(type: 'addon', description: $description, unitAmount: AddonBillingListener::periodPrice((int) $addon->amount_cents, $interval),
                moduleKey: $addon->module_key, metadata: ['seat_count' => 'undetermined', 'contracted_monthly_cents' => (int) $addon->amount_cents]);
        }
        if ($price->billableSeats() <= 0) {
            return null;
        }

        return new PriceLine(type: 'addon', description: $description, unitAmount: AddonBillingListener::periodPrice((int) $price->unitCents, $interval),
            quantity: $price->billableSeats(), moduleKey: $addon->module_key, metadata: self::proof($price));
    }

    /**
     * Written by the renewal, in its locked transaction : each per-seat contract's mark restarts on the new period from
     * the count the renewal billed (Q8 : a decrease is taken into account here, without any credit).
     *
     * @param  list<PriceLine>  $lines  the lines the renewal composed
     * @param  list<string>  $alreadyBilled  module keys whose line the renewal skipped (already billed over the new period)
     */
    public static function recordRenewal(Company $company, CarbonInterface $newPeriodStart, array $lines, array $alreadyBilled = []): void
    {
        $counted = [];
        foreach ($lines as $line) {
            if ($line->moduleKey && isset($line->metadata['counted'])) {
                $counted[$line->moduleKey] = (int) $line->metadata['counted'];
            }
        }
        $rows = CompanyAddonSubscription::withoutGlobalScopes()->where('company_id', $company->id)->where('pricing_model', 'per_seat')
            ->active()->lockForUpdate()->get();
        foreach ($rows as $row) {
            if (! $row->isSeatContract()) {
                continue;
            }
            if (in_array($row->module_key, $alreadyBilled, true)) {
                // its activation invoice already covers the new period (ADR-964.5) : the seats it billed stay the mark
                $row->update(['billed_period_start' => CarbonImmutable::instance($newPeriodStart)->toDateString()]);

                continue;
            }
            $quantity = $counted[$row->module_key] ?? null;
            if ($quantity === null) {
                $price = self::contractPrice($row, $company);
                if (! $price->isDetermined()) {
                    self::alertUndetermined($company, $row->module_key, (string) $price->reason, 'renewal');

                    continue; // the contracted amount and the mark stay as they are
                }
                $quantity = (int) $price->quantity;
            }
            $row->update(['billed_quantity' => $quantity, 'billed_period_start' => CarbonImmutable::instance($newPeriodStart)->toDateString(),
                'amount_cents' => max(0, $quantity - (int) $row->included_quantity) * (int) $row->unit_amount_cents]);
        }
    }
}
