<?php

namespace App\Core\Billing\ReadModels;

use App\Core\Billing\CompanyPaymentProfile;
use App\Core\Billing\CompanyWallet;
use App\Core\Billing\CompanyWalletTransaction;
use App\Core\Billing\CreditNote;
use App\Core\Billing\Dunning\DeclineClassifier;
use App\Core\Billing\Invoice;
use App\Core\Billing\Payment;
use App\Core\Billing\PaymentRefund;
use App\Core\Models\Company;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ADR-962.95 — the Company financial history : one paginated, filterable list read from the three financial sources
 * that already exist (payments, credit notes, wallet movements). No new table, nothing derived from the audit log.
 *
 * Each row says what it IS, so nothing is counted twice :
 *  - nature = funds    : money really moved with the provider (a succeeded or refunded payment) ;
 *  - nature = attempt  : a payment not (yet) collected (pending, processing, failed) — never a debit ;
 *  - nature = document : a credit note — a refund proves nothing by itself (5c completes the refund life cycle) ;
 *  - nature = wallet   : an internal movement of the Leezr balance — not a bank flow.
 *
 * Company projection = an ALLOW-LIST of fields (no provider id, idempotency key, correlation id, account code, raw
 * metadata, raw provider message, admin text). Tenant isolation : payments and credit notes by company_id, wallet
 * movements through the company's own wallet — never through an id sent by the browser.
 */
final class CompanyFinancialHistoryReadService
{
    public const TYPES = ['payment', 'credit_note', 'wallet', 'refund'];

    private const INVOICE_SOURCES = ['invoice_payment', 'batch_pay', 'dunning_payment', 'dunning_split_payment'];

    /** @param array{type?:string,status?:string,from?:string,to?:string} $filters */
    public static function page(Company $company, array $filters, int $page = 1, int $perPage = 20): array
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $union = self::union($company, $filters);

        $total = $union ? DB::query()->fromSub($union, 'h')->count() : 0;
        // Stable order : time, then a fixed kind rank, then id — two pages never overlap nor skip a row
        $keys = $union ? DB::query()->fromSub($union, 'h')
            ->orderByDesc('occurred_at')->orderBy('kind_rank')->orderByDesc('id')
            ->forPage($page, $perPage)->get() : collect();

        return [
            'data' => self::hydrate($company, $keys),
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /** One operation with what is linked to it, or null when it is not the company's. */
    public static function detail(Company $company, string $type, int $id): ?array
    {
        $row = match ($type) {
            'payment' => Payment::where('company_id', $company->id)->find($id),
            'credit_note' => CreditNote::where('company_id', $company->id)->whereIn('status', ['issued', 'applied'])->find($id),
            'wallet' => ($wallet = self::wallet($company)) ? CompanyWalletTransaction::where('wallet_id', $wallet->id)->find($id) : null,
            'refund' => PaymentRefund::where('company_id', $company->id)->find($id),
            default => null,
        };
        if (! $row) {
            return null;
        }

        $item = self::project($company, $type, $row, self::invoicesFor($company, collect([$row]), $type));
        $invoiceId = $item['invoice']['id'] ?? null;

        // What else touched the same invoice : payment attempts, credit notes, wallet movements (all company-scoped)
        $related = [];
        if ($invoiceId) {
            $related = self::page($company, ['invoice_id' => $invoiceId], 1, 50)['data'];
            $related = array_values(array_filter($related, fn ($r) => $r['ref'] !== $item['ref']));
        }
        if ($type === 'credit_note' && $row->wallet_transaction_id && ($tx = self::walletTx($company, (int) $row->wallet_transaction_id))) {
            $ref = 'wallet:'.$tx->id;
            if (! collect($related)->contains('ref', $ref)) {
                $related[] = self::project($company, 'wallet', $tx, []);
            }
        }

        return ['item' => $item, 'related' => $related];
    }

    private static function union(Company $company, array $f): ?Builder
    {
        $types = isset($f['type']) && in_array($f['type'], self::TYPES, true) ? [$f['type']] : self::TYPES;
        $parts = [];

        if (in_array('payment', $types, true)) {
            $q = DB::table('payments')->where('company_id', $company->id)
                ->selectRaw("'payment' as kind, 1 as kind_rank, id, created_at as occurred_at");
            if (! empty($f['status'])) {
                $q->where('status', $f['status']);
            }
            if (! empty($f['invoice_id'])) {
                $q->where('invoice_id', $f['invoice_id']);
            }
            $parts[] = self::period($q, 'created_at', $f);
        }
        if (in_array('credit_note', $types, true)) {
            $q = DB::table('credit_notes')->where('company_id', $company->id)->whereIn('status', ['issued', 'applied'])
                ->selectRaw("'credit_note' as kind, 2 as kind_rank, id, issued_at as occurred_at");
            if (! empty($f['status'])) {
                $q->where('status', $f['status']);
            }
            if (! empty($f['invoice_id'])) {
                $q->where('invoice_id', $f['invoice_id']);
            }
            $parts[] = self::period($q, 'issued_at', $f);
        }
        if (in_array('refund', $types, true)) { // ADR-962.97 — a restitution and its life cycle
            $q = DB::table('payment_refunds')->where('company_id', $company->id)
                ->selectRaw("'refund' as kind, 4 as kind_rank, id, created_at as occurred_at");
            if (! empty($f['status'])) {
                $q->where('status', $f['status']);
            }
            if (! empty($f['invoice_id'])) {
                $q->where('invoice_id', $f['invoice_id']);
            }
            $parts[] = self::period($q, 'created_at', $f);
        }
        if (in_array('wallet', $types, true) && ($wallet = self::wallet($company))) {
            $q = DB::table('company_wallet_transactions')->where('wallet_id', $wallet->id)
                ->selectRaw("'wallet' as kind, 3 as kind_rank, id, created_at as occurred_at");
            if (! empty($f['status'])) {
                $q->where('type', $f['status']); // credit | debit
            }
            if (! empty($f['invoice_id'])) {
                $q->whereIn('source_type', self::INVOICE_SOURCES)->where('source_id', $f['invoice_id']);
            }
            $parts[] = self::period($q, 'created_at', $f);
        }

        if ($parts === []) {
            return null;
        }
        $union = array_shift($parts);
        foreach ($parts as $p) {
            $union->unionAll($p);
        }

        return $union;
    }

    private static function period(Builder $q, string $col, array $f): Builder
    {
        if (! empty($f['from'])) {
            $q->where($col, '>=', $f['from'].' 00:00:00');
        }
        if (! empty($f['to'])) {
            $q->where($col, '<=', $f['to'].' 23:59:59');
        }

        return $q;
    }

    private static function hydrate(Company $company, $keys): array
    {
        $byKind = $keys->groupBy('kind')->map(fn ($g) => $g->pluck('id')->all());
        $payments = Payment::where('company_id', $company->id)->whereIn('id', $byKind['payment'] ?? [])->get()->keyBy('id');
        $notes = CreditNote::where('company_id', $company->id)->whereIn('id', $byKind['credit_note'] ?? [])->get()->keyBy('id');
        $wallet = self::wallet($company);
        $txs = $wallet ? CompanyWalletTransaction::where('wallet_id', $wallet->id)->whereIn('id', $byKind['wallet'] ?? [])->get()->keyBy('id') : collect();
        $refunds = PaymentRefund::where('company_id', $company->id)->whereIn('id', $byKind['refund'] ?? [])->get()->keyBy('id');

        $invoices = self::invoicesFor($company, $payments->values(), 'payment')
            + self::invoicesFor($company, $notes->values(), 'credit_note')
            + self::invoicesFor($company, $txs->values(), 'wallet')
            + self::invoicesFor($company, $refunds->values(), 'refund');

        return $keys->map(function ($k) use ($company, $payments, $notes, $txs, $refunds, $invoices) {
            $row = match ($k->kind) { 'payment' => $payments[$k->id] ?? null, 'credit_note' => $notes[$k->id] ?? null,
                'refund' => $refunds[$k->id] ?? null, default => $txs[$k->id] ?? null };

            return $row ? self::project($company, $k->kind, $row, $invoices) : null;
        })->filter()->values()->all();
    }

    /** @return array<int, Invoice> the linked invoices, company-scoped */
    private static function invoicesFor(Company $company, $rows, string $type): array
    {
        $ids = $rows->map(fn ($r) => self::invoiceIdOf($type, $r))->filter()->unique()->values();

        return $ids->isEmpty() ? [] : Invoice::where('company_id', $company->id)->whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    private static function invoiceIdOf(string $type, $row): ?int
    {
        return match ($type) {
            'payment', 'credit_note', 'refund' => $row->invoice_id ? (int) $row->invoice_id : null,
            'wallet' => in_array($row->source_type, self::INVOICE_SOURCES, true) && $row->source_id ? (int) $row->source_id : null,
        };
    }

    /** The Company projection — an allow-list, field by field. */
    private static function project(Company $company, string $type, $row, array $invoices): array
    {
        $inv = ($id = self::invoiceIdOf($type, $row)) ? ($invoices[$id] ?? null) : null;
        $base = [
            'ref' => $type.':'.$row->id,
            'type' => $type,
            'id' => $row->id,
            'invoice' => $inv ? ['id' => $inv->id, 'number' => $inv->displayNumber()] : null,
            'subscription_id' => $inv?->subscription_id,
        ];

        if ($type === 'payment') {
            return $base + [
                'occurred_at' => $row->created_at?->toISOString(),
                'nature' => in_array($row->status, ['succeeded', 'refunded'], true) ? 'funds' : 'attempt',
                'status' => $row->status,
                'amount' => (int) $row->amount,
                'currency' => $row->currency,
                'channel' => match ($row->provider) { 'stripe' => 'online', 'internal' => 'wallet', default => 'offline' },
                'method' => self::maskedMethod($company, $row),
                'failure_reason' => $row->status === 'failed' ? self::failureReason($row->metadata ?? []) : null,
            ];
        }
        if ($type === 'credit_note') {
            return $base + [
                'occurred_at' => $row->issued_at?->toISOString(),
                'nature' => 'document',
                'status' => $row->status,
                'amount' => (int) $row->amount,
                'currency' => $row->currency ?? $inv?->currency ?? 'EUR',
                'number' => $row->number,
                'kind' => in_array(data_get($row->metadata, 'type'), ['refund', 'stripe_refund', 'refund_wallet'], true) ? 'refund' : 'commercial',
                'refund_ref' => data_get($row->metadata, 'refund_id') ? 'refund:'.data_get($row->metadata, 'refund_id') : null,
                'credited_to_wallet' => $row->status === 'applied' && $row->wallet_transaction_id !== null,
                'wallet_ref' => $row->wallet_transaction_id ? 'wallet:'.$row->wallet_transaction_id : null,
            ];
        }

        if ($type === 'refund') {
            // A restitution : bank money really sent only once the provider confirms ; before, an operation in progress
            return $base + [
                'occurred_at' => $row->created_at?->toISOString(),
                // money GIVEN BACK — never « collected » : confirmed restitution / in progress (or refused) / wallet movement
                'nature' => $row->destination === 'wallet' ? 'wallet' : ($row->status === 'succeeded' ? 'refunded' : 'refund_attempt'),
                'status' => $row->status,
                'amount' => (int) $row->amount,
                'currency' => $row->currency,
                'destination' => $row->destination,
                'reason' => $row->reason_public, // never the internal reason
                'payment_ref' => 'payment:'.$row->payment_id,
                'credit_note_ref' => $row->credit_note_id ? 'credit_note:'.$row->credit_note_id : null,
            ];
        }

        $wallet = self::wallet($company);

        return $base + [
            'occurred_at' => $row->created_at?->toISOString(),
            'nature' => 'wallet',
            'status' => $row->type, // credit | debit
            'amount' => (int) $row->amount,
            'currency' => $wallet?->currency ?? 'EUR',
            'origin' => self::origin($row->source_type),
            'balance_after' => $row->balance_after !== null ? (int) $row->balance_after : null,
            'credit_note_ref' => $row->source_type === 'credit_note' && $row->source_id ? 'credit_note:'.$row->source_id : null,
        ];
    }

    /** A readable origin — never the description an operator may have typed. */
    private static function origin(?string $source): string
    {
        return match ($source) {
            'invoice_payment', 'batch_pay', 'dunning_payment', 'dunning_split_payment' => 'invoice_settlement',
            'credit_note' => 'credit_note',
            'plan_change_proration', 'addon_prorated_credit' => 'proration',
            'overpayment' => 'overpayment',
            'admin_adjustment' => 'adjustment',
            'spend_intent' => 'spend_reservation', // ADR-964.2 — a balance part reserved for a card payment, given back if it fails
            default => 'other',
        };
    }

    /** A normalised, translatable category — never the provider's raw message. */
    private static function failureReason(array $meta): string
    {
        $code = $meta['failure_code'] ?? $meta['bank_failure_code'] ?? null;
        if ($code === 'insufficient_funds') {
            return 'insufficient_funds';
        }

        return match (DeclineClassifier::classify($code, $meta['decline_code'] ?? null, $meta['advice_code'] ?? null)) {
            'authentication' => 'authentication_required',
            'unusable' => 'method_unusable',
            'do_not_retry' => 'refused',
            default => $code ? 'refused' : 'unknown',
        };
    }

    /** « Visa •••• 4242 » from the company's own saved method, when the payment names one. */
    private static function maskedMethod(Company $company, Payment $p): ?string
    {
        $pm = data_get($p->metadata, 'stripe_payment_method');

        return $pm ? CompanyPaymentProfile::where('company_id', $company->id)->where('provider_payment_method_id', $pm)->value('label') : null;
    }

    private static function wallet(Company $company): ?CompanyWallet
    {
        return CompanyWallet::where('company_id', $company->id)->first();
    }

    private static function walletTx(Company $company, int $id): ?CompanyWalletTransaction
    {
        $wallet = self::wallet($company);

        return $wallet ? CompanyWalletTransaction::where('wallet_id', $wallet->id)->find($id) : null;
    }
}
