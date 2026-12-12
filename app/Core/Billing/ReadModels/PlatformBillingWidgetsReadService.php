<?php

namespace App\Core\Billing\ReadModels;

use App\Core\Billing\CreditNote;
use App\Core\Billing\Invoice;
use App\Core\Billing\Subscription;
use App\Core\Billing\LedgerEntry;
use App\Core\Billing\Payment;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Read-only queries for billing dashboard widgets.
 *
 * Company-scoped and global methods. Queries LedgerEntry only (immutable, append-only).
 */
class PlatformBillingWidgetsReadService
{
    /**
     * Resolve the single currency for a company's ledger.
     * Returns null if no entries exist.
     *
     * @throws RuntimeException if mixed currencies detected
     */
    public static function currencyForCompany(int $companyId): ?string
    {
        $currencies = LedgerEntry::where('company_id', $companyId)
            ->distinct()
            ->pluck('currency')
            ->filter()
            ->values();

        if ($currencies->isEmpty()) {
            return null;
        }

        if ($currencies->count() > 1) {
            throw new RuntimeException("Mixed currencies for company {$companyId}: " . $currencies->implode(', '));
        }

        return $currencies->first();
    }

    /**
     * Revenue trend — daily aggregation of REVENUE credits.
     *
     * @return array{labels: string[], series: float[]}
     */
    public static function revenueTrend(int $companyId, Carbon $from, Carbon $to, string $bucket = 'day'): array
    {
        $rows = LedgerEntry::where('company_id', $companyId)
            ->where('entry_type', 'invoice_issued')
            ->where('account_code', 'REVENUE')
            ->whereBetween('recorded_at', [$from, $to])
            ->select(
                DB::raw('DATE(recorded_at) as date_label'),
                DB::raw('SUM(credit) as total')
            )
            ->groupBy('date_label')
            ->orderBy('date_label')
            ->get();

        // Build continuous date range
        $labels = [];
        $seriesMap = [];

        foreach ($rows as $row) {
            $seriesMap[$row->date_label] = (float) $row->total;
        }

        $current = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();
        $series = [];

        while ($current->lte($end)) {
            $key = $current->toDateString();
            $labels[] = $key;
            $series[] = $seriesMap[$key] ?? 0.0;
            $current->addDay();
        }

        return [
            'labels' => $labels,
            'series' => $series,
        ];
    }

    /**
     * Sum of refunds (REFUND debit) in period.
     *
     * @return array{refunds: float}
     */
    public static function refundTotals(int $companyId, Carbon $from, Carbon $to): array
    {
        $total = (float) LedgerEntry::where('company_id', $companyId)
            ->where('entry_type', 'refund_issued')
            ->where('account_code', 'REFUND')
            ->whereBetween('recorded_at', [$from, $to])
            ->sum('debit');

        return ['refunds' => $total];
    }

    /**
     * Sum of revenue (REVENUE credit) in period.
     *
     * @return array{revenue: float}
     */
    public static function revenueTotals(int $companyId, Carbon $from, Carbon $to): array
    {
        $total = (float) LedgerEntry::where('company_id', $companyId)
            ->where('entry_type', 'invoice_issued')
            ->where('account_code', 'REVENUE')
            ->whereBetween('recorded_at', [$from, $to])
            ->sum('credit');

        return ['revenue' => $total];
    }

    /**
     * Net AR outstanding = SUM(debit) - SUM(credit) for account_code=AR.
     *
     * @return array{outstanding: float}
     */
    public static function arOutstanding(int $companyId): array
    {
        $result = LedgerEntry::where('company_id', $companyId)
            ->where('account_code', 'AR')
            ->select(
                DB::raw('COALESCE(SUM(debit), 0) as total_debit'),
                DB::raw('COALESCE(SUM(credit), 0) as total_credit')
            )
            ->first();

        // Integer CENTS (ADR-582): AR net = Σ debit − Σ credit over all AR ledger rows.
        $outstanding = (int) round((float) $result->total_debit - (float) $result->total_credit);

        return ['outstanding' => $outstanding];
    }

    // ── Global (cross-company) methods ──────────────────────────────

    /**
     * Resolve the currency across all companies.
     * Returns single currency, 'MULTI' if mixed, or null if no entries.
     */
    public static function currencyGlobal(): ?string
    {
        $currencies = LedgerEntry::distinct()
            ->pluck('currency')
            ->filter()
            ->values();

        if ($currencies->isEmpty()) {
            return null;
        }

        return $currencies->count() === 1 ? $currencies->first() : 'MULTI';
    }

    /**
     * Global revenue trend — daily aggregation across all companies.
     *
     * @return array{labels: string[], series: float[]}
     */
    public static function revenueTrendGlobal(Carbon $from, Carbon $to): array
    {
        $rows = LedgerEntry::where('entry_type', 'invoice_issued')
            ->where('account_code', 'REVENUE')
            ->whereBetween('recorded_at', [$from, $to])
            ->select(
                DB::raw('DATE(recorded_at) as date_label'),
                DB::raw('SUM(credit) as total')
            )
            ->groupBy('date_label')
            ->orderBy('date_label')
            ->get();

        $seriesMap = [];

        foreach ($rows as $row) {
            // Ledger debit/credit are stored in integer CENTS (ADR-274). Return integer cents so the
            // frontend formats via formatMoney(cents) without a double-scale ×100 (ADR-582).
            $seriesMap[$row->date_label] = (int) round((float) $row->total);
        }

        $labels = [];
        $series = [];
        $current = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();

        while ($current->lte($end)) {
            $key = $current->toDateString();
            $labels[] = $key;
            $series[] = $seriesMap[$key] ?? 0;
            $current->addDay();
        }

        return [
            'labels' => $labels,
            'series' => $series,
        ];
    }

    /**
     * Global refund totals across all companies.
     *
     * @return array{refunds: float}
     */
    public static function refundTotalsGlobal(Carbon $from, Carbon $to): array
    {
        $total = (float) LedgerEntry::where('entry_type', 'refund_issued')
            ->where('account_code', 'REFUND')
            ->whereBetween('recorded_at', [$from, $to])
            ->sum('debit');

        return ['refunds' => $total];
    }

    /**
     * Global revenue totals across all companies.
     *
     * @return array{revenue: float}
     */
    public static function revenueTotalsGlobal(Carbon $from, Carbon $to): array
    {
        $total = (float) LedgerEntry::where('entry_type', 'invoice_issued')
            ->where('account_code', 'REVENUE')
            ->whereBetween('recorded_at', [$from, $to])
            ->sum('credit');

        return ['revenue' => $total];
    }

    /**
     * Global AR outstanding across all companies.
     *
     * @return array{outstanding: float}
     */
    public static function arOutstandingGlobal(): array
    {
        $result = LedgerEntry::where('account_code', 'AR')
            ->select(
                DB::raw('COALESCE(SUM(debit), 0) as total_debit'),
                DB::raw('COALESCE(SUM(credit), 0) as total_credit')
            )
            ->first();

        // Integer CENTS (ADR-582): AR net = Σ debit − Σ credit over all AR ledger rows.
        $outstanding = (int) round((float) $result->total_debit - (float) $result->total_credit);

        return ['outstanding' => $outstanding];
    }

    // ── Dataset methods (ADR-156) ────────────────────────────────

    /**
     * Activity dataset — last payments, invoices, and credit notes.
     */
    public static function activityDataset(string $scope, ?int $companyId, Carbon $from, Carbon $to): array
    {
        $paymentQuery = Payment::with('company:id,name')
            ->whereBetween('created_at', [$from, $to])
            ->orderByDesc('created_at')
            ->limit(5);

        $invoiceQuery = Invoice::with('company:id,name')
            ->whereBetween('issued_at', [$from, $to])
            ->orderByDesc('issued_at')
            ->limit(5);

        $creditNoteQuery = CreditNote::with('company:id,name')
            ->whereBetween('issued_at', [$from, $to])
            ->orderByDesc('issued_at')
            ->limit(5);

        if ($scope === 'company' && $companyId) {
            $paymentQuery->where('company_id', $companyId);
            $invoiceQuery->where('company_id', $companyId);
            $creditNoteQuery->where('company_id', $companyId);
        }

        return [
            'last_payments' => $paymentQuery->get()->map(fn ($p) => [
                'id' => $p->id,
                'company_name' => $p->company?->name,
                'amount' => $p->amount,
                'currency' => $p->currency,
                'status' => $p->status,
                'date' => $p->created_at?->toIso8601String(),
            ])->all(),
            'last_invoices' => $invoiceQuery->get()->map(fn ($i) => [
                'id' => $i->id,
                'company_name' => $i->company?->name,
                'number' => $i->number,
                'amount' => $i->amount,
                'currency' => $i->currency,
                'status' => $i->status,
                'date' => $i->issued_at?->toIso8601String(),
            ])->all(),
            'last_refunds' => $creditNoteQuery->get()->map(fn ($cn) => [
                'id' => $cn->id,
                'company_name' => $cn->company?->name,
                'amount' => $cn->amount,
                'currency' => $cn->currency,
                'reason' => $cn->reason,
                'status' => $cn->status,
                'date' => $cn->issued_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * KPIs dataset — revenue, refunds, AR outstanding.
     */
    public static function kpisDataset(string $scope, ?int $companyId, Carbon $from, Carbon $to): array
    {
        // Cache global KPIs for 10 minutes (ADR-312). ADR-862 : the key carries the ledger's last entry id, so an invoice
        // issued a minute ago is counted at once (the cache saved the sums, it served a stale « invoiced this month »).
        // The ledger is append-only : a new entry = a new id ; one indexed MAX(id) replaces three sums.
        if ($scope === 'global') {
            $cacheKey = 'billing_widgets:kpis_global:'.md5($from->toDateString().$to->toDateString().'|'.(int) LedgerEntry::max('id'));

            return Cache::remember($cacheKey, 600, fn () => static::kpisDatasetRaw($scope, $companyId, $from, $to));
        }

        return static::kpisDatasetRaw($scope, $companyId, $from, $to);
    }

    private static function kpisDatasetRaw(string $scope, ?int $companyId, Carbon $from, Carbon $to): array
    {
        $revenueQuery = LedgerEntry::where('entry_type', 'invoice_issued')
            ->where('account_code', 'REVENUE')
            ->whereBetween('recorded_at', [$from, $to]);

        $refundQuery = LedgerEntry::where('entry_type', 'refund_issued')
            ->where('account_code', 'REFUND')
            ->whereBetween('recorded_at', [$from, $to]);

        $arQuery = LedgerEntry::where('account_code', 'AR');

        if ($scope === 'company' && $companyId) {
            $revenueQuery->where('company_id', $companyId);
            $refundQuery->where('company_id', $companyId);
            $arQuery->where('company_id', $companyId);
            $currency = static::currencyForCompany($companyId);
        } else {
            $currency = static::currencyGlobal();
        }

        // ADR-968.4 — integer cents PER CURRENCY (never a float, never a sum across currencies) ; the scalars are the
        // reporting currency's when several currencies exist. « outstanding » is the canonical receivable (invoices'
        // remaining amounts, ReceivablesReadService) — the ledger AR is not reversed on a void, it overstated the claim.
        $byCurrency = [];
        foreach ((clone $revenueQuery)->selectRaw('currency, sum(credit) as v')->groupBy('currency')->pluck('v', 'currency') as $cur => $v) {
            $byCurrency[strtoupper((string) $cur)]['revenue'] = (int) $v;
        }
        foreach ((clone $refundQuery)->selectRaw('currency, sum(debit) as v')->groupBy('currency')->pluck('v', 'currency') as $cur => $v) {
            $byCurrency[strtoupper((string) $cur)]['refunds'] = (int) $v;
        }
        foreach (app(ReceivablesReadService::class)->snapshot($scope === 'company' ? $companyId : null)['currencies'] as $cur => $c) {
            $byCurrency[$cur]['outstanding'] = $c['outstanding_cents'];
        }
        foreach ($byCurrency as $cur => $c) {
            $byCurrency[$cur] = $c + ['revenue' => 0, 'refunds' => 0, 'outstanding' => 0];
        }
        ksort($byCurrency);
        $slice = $currency !== null && $currency !== 'MULTI' && isset($byCurrency[$currency]) ? $byCurrency[$currency]
            : ($byCurrency[strtoupper((string) config('billing.reporting_currency', 'EUR'))] ?? ['revenue' => 0, 'refunds' => 0, 'outstanding' => 0]);
        [$revenue, $refunds, $outstanding] = [$slice['revenue'], $slice['refunds'], $slice['outstanding']];

        // ADR-841 : the MRR KPI is the shared Billing definition (was always null : the « MRR » widget showed nothing)
        $portfolio = app(\App\Core\Billing\BillingMetricsCalculationService::class)->recurringPortfolio();
        $mrrCents = $scope === 'company' && $companyId ? ($portfolio['companies'][$companyId]['monthly'] ?? 0) : $portfolio['mrr'];

        return [
            // all amounts : integer CENTS (ledger)
            'revenue' => $revenue,      // invoiced HT (ledger REVENUE at issue) over the period
            'refunds' => $refunds,      // refunded (ledger REFUND) over the period
            'outstanding' => $outstanding, // still due (ledger AR), all periods
            'currency' => $currency,
            'mrr' => $mrrCents, // integer cents, like every amount of this dataset
            'by_currency' => $byCurrency,
            'multi_currency' => count($byCurrency) > 1,
            'period' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'timezone' => \App\Modules\Dashboard\PeriodParser::timezone()],
            'computed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Risk dataset — failed payments, overdue invoices, failure reasons.
     */
    public static function riskDataset(string $scope, ?int $companyId): array
    {
        // Cache global risk data for 10 minutes (ADR-312)
        if ($scope === 'global') {
            return Cache::remember('billing_widgets:risk_global', 600, fn () => static::riskDatasetRaw($scope, $companyId));
        }

        return static::riskDatasetRaw($scope, $companyId);
    }

    private static function riskDatasetRaw(string $scope, ?int $companyId): array
    {
        $failedQuery = Payment::where('status', 'failed')
            ->where('created_at', '>=', now()->subDays(7));

        if ($scope === 'company' && $companyId) {
            $failedQuery->where('company_id', $companyId);
        }
        $failedCount = $failedQuery->count();

        // ADR-968.3 — « invoices late, awaiting collection » = the canonical PAST DUE (impayé échu) : every valid claim whose due
        // instant has passed, open or overdue (the former query kept `open` only, so an invoice already in dunning vanished)
        $receivables = app(ReceivablesReadService::class)->snapshot($scope === 'company' ? $companyId : null);
        $overdueCount = array_sum(array_column($receivables['currencies'], 'past_due_count'));

        // ADR-629 (LOT 7): renewals BLOCKED for tariff review (ADR-593) — contracted price unreliable
        // (null/provisional) or flagged, on a current subscription. These are NOT billed (anti-retro).
        // Distinct from dunning (overdue invoices) and from failed payments.
        $blockedQuery = Subscription::whereIn('status', ['active', 'trialing', 'past_due'])
            ->where('is_current', 1)
            ->where(fn ($q) => $q->whereNull('plan_price_source')
                ->orWhere('plan_price_source', 'provisional')
                ->orWhereJsonContains('metadata->pricing_review_required', true));
        if ($scope === 'company' && $companyId) {
            $blockedQuery->where('company_id', $companyId);
        }
        $blockedRenewals = $blockedQuery->count();

        // Top failure reasons from payment metadata
        $reasonQuery = Payment::where('status', 'failed')
            ->where('created_at', '>=', now()->subDays(7));

        if ($scope === 'company' && $companyId) {
            $reasonQuery->where('company_id', $companyId);
        }

        $reasons = $reasonQuery->get()
            ->groupBy(fn ($p) => $p->metadata['failure_reason'] ?? 'unknown')
            ->map(fn ($group, $reason) => ['reason' => $reason, 'count' => $group->count()])
            ->sortByDesc('count')
            ->values()
            ->take(5)
            ->all();

        return [
            'failed_payments_7d' => $failedCount,
            'pending_dunning' => $overdueCount,
            'past_due_by_currency' => array_map(fn ($c) => ['past_due_cents' => $c['past_due_cents'], 'in_dunning_cents' => $c['in_dunning_cents'],
                'in_recovery_cents' => $c['in_recovery_cents']], $receivables['currencies']),
            'computed_at' => $receivables['as_of'], // ADR-968.7 — freshness of a cached dataset
            'blocked_renewals' => $blockedRenewals,
            'top_failure_reasons' => $reasons,
        ];
    }

    /**
     * Timeseries dataset — revenue trend + cashflow trend.
     */
    public static function timeseriesDataset(string $scope, ?int $companyId, Carbon $from, Carbon $to): array
    {
        $revenueQuery = LedgerEntry::where('entry_type', 'invoice_issued')
            ->where('account_code', 'REVENUE')
            ->whereBetween('recorded_at', [$from, $to])
            ->select(
                DB::raw('DATE(recorded_at) as date_label'),
                DB::raw('SUM(credit) as total')
            )
            ->groupBy('date_label')
            ->orderBy('date_label');

        $cashflowQuery = LedgerEntry::where('entry_type', 'payment_received')
            ->where('account_code', 'CASH')
            ->whereBetween('recorded_at', [$from, $to])
            ->select(
                DB::raw('DATE(recorded_at) as date_label'),
                DB::raw('SUM(debit) as total')
            )
            ->groupBy('date_label')
            ->orderBy('date_label');

        if ($scope === 'company' && $companyId) {
            $revenueQuery->where('company_id', $companyId);
            $cashflowQuery->where('company_id', $companyId);
            $currency = static::currencyForCompany($companyId);
        } else {
            $currency = static::currencyGlobal();
        }

        // ADR-968.9 — the same series PER CURRENCY (the scalar series above mix currencies when there are several :
        // read them only when currency is not 'MULTI'). Integer cents ; a currency absent from the window is absent.
        // one query per series (date × currency) ; the scalar series is their per-day sum
        $revenueRaw = $revenueQuery->addSelect('currency')->groupBy('currency')->get();
        $cashflowRaw = $cashflowQuery->addSelect('currency')->groupBy('currency')->get();
        $byCur = fn ($rows) => $rows->groupBy(fn ($r) => strtoupper((string) $r->currency));
        $perDay = fn ($rows) => $rows->groupBy('date_label')->map(fn ($g, $d) => (object) ['date_label' => $d, 'total' => $g->sum(fn ($r) => (float) $r->total)])->values();
        $revenueByCur = $byCur($revenueRaw);
        $cashflowByCur = $byCur($cashflowRaw);
        $perCurrency = [];
        foreach ($revenueByCur->keys()->merge($cashflowByCur->keys())->unique()->sort()->values() as $cur) {
            $perCurrency[$cur] = [
                'revenue_trend' => static::buildContinuousSeries($revenueByCur[$cur] ?? collect(), $from, $to),
                'cashflow_trend' => static::buildContinuousSeries($cashflowByCur[$cur] ?? collect(), $from, $to),
            ];
        }

        $revenueRows = $perDay($revenueRaw);
        $cashflowRows = $perDay($cashflowRaw);

        return [
            'revenue_trend' => static::buildContinuousSeries($revenueRows, $from, $to),
            'cashflow_trend' => static::buildContinuousSeries($cashflowRows, $from, $to),
            'currency' => $currency,
            'by_currency' => $perCurrency,
        ];
    }

    /**
     * Build continuous date series filling gaps with 0.
     */
    public static function buildContinuousSeries($rows, Carbon $from, Carbon $to): array
    {
        $seriesMap = [];

        foreach ($rows as $row) {
            // Ledger debit/credit are stored in integer CENTS (ADR-274). Return integer cents so the
            // frontend formats via formatMoney(cents) without a double-scale ×100 (ADR-582).
            $seriesMap[$row->date_label] = (int) round((float) $row->total);
        }

        $labels = [];
        $series = [];
        $current = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();

        while ($current->lte($end)) {
            $key = $current->toDateString();
            $labels[] = $key;
            $series[] = $seriesMap[$key] ?? 0;
            $current->addDay();
        }

        return ['labels' => $labels, 'series' => $series];
    }
}
