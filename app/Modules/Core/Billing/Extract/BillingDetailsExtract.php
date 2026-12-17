<?php

namespace App\Modules\Core\Billing\Extract;

use App\Core\Billing\ReadModels\CompanyBillingReadService;
use App\Core\DataExtract\DatasetDefinition;
use App\Core\DataExtract\ExtractSink;
use App\Core\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * P1b-2 (ADR-966) — the company's billing detail, appended after the historical invoices / subscriptions (unchanged) :
 * invoice lines, credit notes, payments, refunds, wallet movements, add-on subscriptions, payment methods (display only).
 * Amounts in cents → decimals with a comma, as the historical billing files. Platform-internal data (internal reasons,
 * provider contradictions, errors, provider identifiers and metadata, who acted at Platform) is never exported.
 */
final class BillingDetailsExtract
{
    private const TENANT = ['company_id' => 'tenant key (implicit : the archive is one company)'];

    private const PROVIDER = 'provider-side technical identifier (not a company data ; reconciliation is done by Platform)';

    private const META = 'technical metadata of the billing engine / payment provider (internal) ; business content is in the exported columns';

    private const FILES = [
        'invoice_lines' => ['invoice_number', 'type', 'module_key', 'description', 'quantity', 'unit_amount', 'amount', 'period_start', 'period_end', 'created_at'],
        'credit_notes' => ['number', 'invoice_number', 'amount', 'currency', 'reason', 'status', 'issued_at', 'applied_at', 'billing_snapshot', 'created_at'],
        'payments' => ['invoice_number', 'amount', 'currency', 'status', 'provider', 'created_at', 'updated_at'],
        'refunds' => ['invoice_number', 'credit_note_number', 'amount', 'currency', 'destination', 'origin', 'status', 'reason', 'processed_at', 'created_at'],
        'wallet' => ['currency', 'type', 'amount', 'balance_after', 'source_type', 'description', 'created_at'],
        'addons' => ['module_key', 'interval', 'amount', 'currency', 'activated_at', 'deactivated_at', 'deactivation_reason', 'created_at',
            // BILL-SEAT-01 — the per-seat contract terms (empty for a flat add-on or a historical row)
            'pricing_model', 'pricing_metric', 'included_quantity', 'seat_unit_amount', 'billed_quantity', 'billed_period_start',
            'seat_settlement_due_at', 'seat_settlement_quantity'], // a failed final recount at cancellation, pending settlement
        'payment_methods' => ['provider', 'method', 'label', 'brand', 'last4', 'expires', 'is_default', 'preferred_debit_day', 'created_at'],
        // P1c-4 (ADR-966.30) — what the historical invoices.csv / subscriptions.csv (format kept) do not carry, joined by their id
        'invoice_details' => ['invoice_id', 'number', 'annexe_suffix', 'parent_invoice_number', 'subscription_id', 'tax_rate', 'tax_exemption_reason', 'coupon', 'wallet_credit_applied',
            'finalized_at', 'voided_at', 'notes', 'billing_snapshot', 'metadata', 'created_at', 'updated_at'],
        'subscription_details' => ['subscription_id', 'plan', 'trial_ends_at', 'billing_anchor_day', 'coupon', 'coupon_months_remaining', 'is_current', 'metadata', 'updated_at'],
    ];

    /** P1c-4 — the identity of the company frozen on an invoice at issue (InvoiceIssuer::buildBillingSnapshot), key by key */
    private const SNAPSHOT_KEYS = ['company_name', 'company_legal_name', 'market_key', 'market_name', 'market_locale', 'currency', 'legal_status_key', 'legal_status_name',
        'is_vat_applicable', 'vat_rate', 'vat_number', 'siret', 'billing_address', 'billing_email'];

    private const PLATFORM_POLICY = 'platform internal : how the Platform set the price (its commercial policy and engine version), not a company data';

    /** @return list<DatasetDefinition> */
    public static function datasets(): array
    {
        return [new DatasetDefinition(key: 'core.billing:billing_details', scope: 'company', order: 150, format: 'csv',
            paths: array_map(fn ($f) => "billing/$f.csv", array_keys(self::FILES)), columns: array_values(array_unique(array_merge(...array_values(self::FILES)))),
            sensitivity: 'standard', permission: 'billing.manage', temporal: 'created_at',
            // P1c-3 (ADR-966.27) — amounts formatted from integer cents ; instants as recorded (UTC)
            columnTypes: ['invoice_number,credit_note_number' => 'identifier?', 'credit_notes.csv#number' => 'identifier',
                'type,status,provider,method,interval,destination,origin,source_type' => 'code', 'module_key,brand' => 'code?',
                'description,reason,label,deactivation_reason' => 'text?', 'quantity' => 'integer', 'unit_amount,amount,balance_after' => 'decimal_comma',
                'currency' => 'currency', 'period_start,period_end' => 'date?', 'created_at' => 'datetime_utc?',
                'updated_at,issued_at,activated_at' => 'datetime_utc', 'applied_at,processed_at,deactivated_at' => 'datetime_utc?',
                'billing_snapshot' => 'json?', 'last4' => 'identifier?', 'expires' => 'month_year?', 'is_default' => 'boolean', 'preferred_debit_day' => 'integer?',
                'invoice_id,subscription_id' => 'integer', 'pricing_model,pricing_metric' => 'code?', 'included_quantity,billed_quantity,seat_settlement_quantity' => 'integer?', 'seat_settlement_due_at' => 'datetime_utc?',
                'seat_unit_amount' => 'decimal_comma?', 'billed_period_start' => 'date?', 'invoice_details.csv#subscription_id' => 'integer?', 'invoice_details.csv#number' => 'identifier?', 'annexe_suffix,parent_invoice_number,coupon' => 'identifier?',
                'tax_rate' => 'decimal?', 'tax_exemption_reason,notes' => 'text?', 'wallet_credit_applied' => 'decimal_comma', 'finalized_at,voided_at,trial_ends_at' => 'datetime_utc?',
                'metadata' => 'json?', 'plan' => 'code', 'billing_anchor_day,coupon_months_remaining' => 'integer?', 'is_current' => 'boolean'],
            references: ['invoice_number' => 'billing/invoices.csv#number', 'credit_note_number' => 'billing/credit_notes.csv#number',
                'invoice_details.csv#invoice_id' => 'billing/invoices.csv#invoice_id', 'invoice_details.csv#parent_invoice_number' => 'billing/invoices.csv#number',
                'invoice_details.csv#subscription_id' => 'billing/subscriptions.csv#subscription_id', 'subscription_details.csv#subscription_id' => 'billing/subscriptions.csv#subscription_id'],
            tables: ['invoice_lines', 'credit_notes', 'payments', 'payment_refunds', 'company_wallets', 'company_wallet_transactions', 'company_addon_subscriptions', 'company_payment_profiles', 'invoices', 'subscriptions'],
            sourceColumns: [
                'invoice_lines' => ['invoice_id', 'type', 'module_key', 'description', 'quantity', 'unit_amount', 'amount', 'period_start', 'period_end', 'created_at'],
                'credit_notes' => ['number', 'invoice_id', 'amount', 'currency', 'reason', 'status', 'issued_at', 'applied_at', 'billing_snapshot', 'created_at'],
                'payments' => ['invoice_id', 'amount', 'currency', 'status', 'provider', 'created_at', 'updated_at'],
                'payment_refunds' => ['invoice_id', 'credit_note_id', 'amount', 'currency', 'destination', 'origin', 'status', 'reason_public', 'processed_at', 'created_at'],
                'company_wallets' => ['currency'],
                'company_wallet_transactions' => ['wallet_id', 'type', 'amount', 'balance_after', 'source_type', 'description', 'created_at'],
                'company_addon_subscriptions' => ['module_key', 'interval', 'amount_cents', 'currency', 'activated_at', 'deactivated_at', 'deactivation_reason', 'created_at',
                    'pricing_model', 'pricing_metric', 'included_quantity', 'unit_amount_cents', 'billed_quantity', 'billed_period_start', 'seat_settlement_due_at', 'seat_settlement_quantity'],
                'company_payment_profiles' => ['provider_key', 'method_key', 'label', 'metadata', 'is_default', 'preferred_debit_day', 'created_at'],
                'invoices' => ['id', 'number', 'annexe_suffix', 'parent_invoice_id', 'subscription_id', 'tax_rate_bps', 'tax_exemption_reason', 'coupon_id', 'wallet_credit_applied',
                    'finalized_at', 'voided_at', 'notes', 'billing_snapshot', 'metadata', 'created_at', 'updated_at'],
                'subscriptions' => ['id', 'plan_key', 'trial_ends_at', 'billing_anchor_day', 'coupon_id', 'coupon_months_remaining', 'is_current', 'metadata', 'updated_at'],
            ],
            excludedColumns: [
                'invoice_lines' => ['id' => 'technical id', 'metadata' => self::META],
                'credit_notes' => self::TENANT + ['id' => 'technical id', 'wallet_transaction_id' => 'technical link ; the movement is in wallet.csv', 'metadata' => self::META, 'updated_at' => 'technical timestamp'],
                'payments' => self::TENANT + ['id' => 'technical id', 'subscription_id' => 'technical link ; the invoice carries the subscription period', 'provider_payment_id' => self::PROVIDER, 'metadata' => self::META],
                'payment_refunds' => self::TENANT + ['id' => 'technical id', 'payment_id' => 'technical link ; the invoice identifies the payment', 'regularizes_refund_id' => 'technical link between refund attempts',
                    'provider_status' => 'provider-side technical status', 'provider' => 'payment provider (technical)', 'provider_refund_id' => self::PROVIDER, 'idempotency_key' => 'technical duplicate guard',
                    'reason_internal' => 'Platform internal note', 'failure_code' => 'provider error code (technical)', 'last_error' => 'technical error message', 'requested_by' => 'Platform operator',
                    'contradiction_at' => 'Platform reconciliation (internal)', 'contradiction' => 'Platform reconciliation (internal)', 'contradiction_resolved_at' => 'Platform reconciliation (internal)',
                    'contradiction_resolved_by' => 'Platform operator', 'contradiction_note' => 'Platform internal note', 'updated_at' => 'technical timestamp'],
                'company_wallets' => self::TENANT + ['id' => 'technical id', 'cached_balance' => 'cache : the balance is the last balance_after of wallet.csv', 'created_at' => 'technical timestamp', 'updated_at' => 'technical timestamp'],
                'company_wallet_transactions' => ['id' => 'technical id', 'source_id' => 'technical link (source_type kept)', 'actor_type' => 'Platform / system actor (internal)', 'actor_id' => 'Platform operator',
                    'idempotency_key' => 'technical duplicate guard', 'metadata' => self::META],
                'company_addon_subscriptions' => self::TENANT + ['id' => 'technical id', 'spend_intent_id' => 'Platform payment intent (internal)', 'updated_at' => 'technical timestamp'],
                'company_payment_profiles' => self::TENANT + ['id' => 'technical id', 'provider_payment_method_id' => self::PROVIDER.' — payment method token, never exported', 'updated_at' => 'technical timestamp'],
                'invoices' => self::TENANT + ['billing_model_version' => self::PLATFORM_POLICY, 'renewal_key' => 'technical duplicate guard of the renewal', 'provider' => 'payment provider (technical)',
                    'provider_invoice_id' => self::PROVIDER, 'retry_count' => 'technical : the Platform\'s collection retry schedule', 'next_retry_at' => 'technical : the Platform\'s collection retry schedule']
                    + array_fill_keys(['amount', 'subtotal', 'tax_amount', 'amount_due', 'period_start', 'period_end', 'currency', 'status', 'issued_at', 'due_at', 'paid_at'], 'exported by core.billing:billing (billing/invoices.csv)'),
                'subscriptions' => self::TENANT + ['plan_price_source' => self::PLATFORM_POLICY, 'v2_effective_at' => self::PLATFORM_POLICY, 'commercial_policy_version' => self::PLATFORM_POLICY,
                    'provider' => 'payment provider (technical)', 'provider_subscription_id' => self::PROVIDER]
                    + array_fill_keys(['interval', 'plan_price_cents', 'status', 'current_period_start', 'current_period_end', 'cancel_at_period_end', 'created_at'], 'exported by core.billing:billing (billing/subscriptions.csv)'),
            ],
            produce: fn (Company $c, ExtractSink $sink) => self::produce($c, $sink))];
    }

    private static function money($cents): string
    {
        return $cents === null ? '' : number_format($cents / 100, 2, ',', '');
    }

    private static function produce(Company $company, ExtractSink $sink): void
    {
        $id = $company->id;
        $numbers = DB::table('invoices')->where('company_id', $id)->pluck('number', 'id');
        $coupons = DB::table('billing_coupons')->pluck('code', 'id');
        $json = new \App\Core\DataExtract\JsonProjection;
        $notes = DB::table('credit_notes')->where('company_id', $id)->pluck('number', 'id');
        $rows = [
            'invoice_lines' => function () use ($id) {
                $q = DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')->where('i.company_id', $id)
                    ->select('i.number', 'l.type', 'l.module_key', 'l.description', 'l.quantity', 'l.unit_amount', 'l.amount', 'l.period_start', 'l.period_end', 'l.created_at')->orderBy('l.invoice_id')->orderBy('l.id');
                foreach ($q->cursor() as $l) {
                    yield ['invoice_number' => $l->number, 'type' => $l->type, 'module_key' => $l->module_key, 'description' => $l->description, 'quantity' => $l->quantity,
                        'unit_amount' => self::money($l->unit_amount), 'amount' => self::money($l->amount), 'period_start' => $l->period_start, 'period_end' => $l->period_end, 'created_at' => $l->created_at];
                }
            },
            'credit_notes' => function () use ($id, $numbers) {
                foreach (DB::table('credit_notes')->where('company_id', $id)->orderBy('issued_at')->orderBy('id')->cursor() as $n) {
                    yield ['number' => $n->number, 'invoice_number' => $numbers[$n->invoice_id] ?? '', 'amount' => self::money($n->amount), 'currency' => $n->currency, 'reason' => $n->reason,
                        'status' => $n->status, 'issued_at' => $n->issued_at, 'applied_at' => $n->applied_at, 'billing_snapshot' => $n->billing_snapshot, 'created_at' => $n->created_at];
                }
            },
            'payments' => function () use ($id, $numbers) {
                foreach (DB::table('payments')->where('company_id', $id)->orderBy('created_at')->orderBy('id')->cursor() as $p) {
                    yield ['invoice_number' => $numbers[$p->invoice_id] ?? '', 'amount' => self::money($p->amount), 'currency' => $p->currency, 'status' => $p->status,
                        'provider' => $p->provider, 'created_at' => $p->created_at, 'updated_at' => $p->updated_at];
                }
            },
            'refunds' => function () use ($id, $numbers, $notes) {
                foreach (DB::table('payment_refunds')->where('company_id', $id)->orderBy('created_at')->orderBy('id')->cursor() as $r) {
                    yield ['invoice_number' => $numbers[$r->invoice_id] ?? '', 'credit_note_number' => $notes[$r->credit_note_id] ?? '', 'amount' => self::money($r->amount), 'currency' => $r->currency,
                        'destination' => $r->destination, 'origin' => $r->origin, 'status' => $r->status, 'reason' => $r->reason_public, 'processed_at' => $r->processed_at, 'created_at' => $r->created_at];
                }
            },
            'wallet' => function () use ($id) {
                $q = DB::table('company_wallet_transactions as t')->join('company_wallets as w', 'w.id', '=', 't.wallet_id')->where('w.company_id', $id)
                    ->select('w.currency', 't.type', 't.amount', 't.balance_after', 't.source_type', 't.description', 't.created_at')->orderBy('t.created_at')->orderBy('t.id');
                foreach ($q->cursor() as $t) {
                    // the SAME rule as the company's billing screen (ADR-962.95) : an operator's free reason or a spend reservation's
                    // technical label is replaced by a generic label ; system descriptions are kept
                    $safe = CompanyBillingReadService::companySafeSources([['source_type' => $t->source_type, 'description' => $t->description]])[0];
                    yield ['currency' => $t->currency, 'type' => $t->type, 'amount' => self::money($t->amount), 'balance_after' => self::money($t->balance_after),
                        'source_type' => $t->source_type, 'description' => $safe['description'], 'created_at' => $t->created_at];
                }
            },
            'addons' => function () use ($id) {
                foreach (DB::table('company_addon_subscriptions')->where('company_id', $id)->orderBy('activated_at')->orderBy('id')->cursor() as $a) {
                    yield ['module_key' => $a->module_key, 'interval' => $a->interval, 'amount' => self::money($a->amount_cents), 'currency' => $a->currency, 'activated_at' => $a->activated_at,
                        'deactivated_at' => $a->deactivated_at, 'deactivation_reason' => $a->deactivation_reason, 'created_at' => $a->created_at,
                        'pricing_model' => $a->pricing_model, 'pricing_metric' => $a->pricing_metric, 'included_quantity' => $a->included_quantity,
                        'seat_unit_amount' => $a->unit_amount_cents === null ? null : self::money($a->unit_amount_cents), 'billed_quantity' => $a->billed_quantity,
                        'billed_period_start' => $a->billed_period_start, 'seat_settlement_due_at' => $a->seat_settlement_due_at, 'seat_settlement_quantity' => $a->seat_settlement_quantity];
                }
            },
            'payment_methods' => function () use ($id) {
                foreach (DB::table('company_payment_profiles')->where('company_id', $id)->orderBy('created_at')->orderBy('id')->cursor() as $m) {
                    $card = json_decode($m->metadata ?? '[]', true) ?: [];
                    yield ['provider' => $m->provider_key, 'method' => $m->method_key, 'label' => $m->label, 'brand' => $card['brand'] ?? '', 'last4' => $card['last4'] ?? '',
                        'expires' => isset($card['exp_month'], $card['exp_year']) ? sprintf('%02d/%d', $card['exp_month'], $card['exp_year']) : '',
                        'is_default' => $m->is_default ? 'yes' : 'no', 'preferred_debit_day' => $m->preferred_debit_day, 'created_at' => $m->created_at];
                }
            },
            'invoice_details' => function () use ($id, $numbers, $coupons, $json) {
                foreach (DB::table('invoices')->where('company_id', $id)->orderBy('id')->cursor() as $i) {
                    yield ['invoice_id' => $i->id, 'number' => $i->number, 'annexe_suffix' => $i->annexe_suffix, 'parent_invoice_number' => $numbers[$i->parent_invoice_id] ?? '',
                        'subscription_id' => $i->subscription_id, 'tax_rate' => $i->tax_rate_bps === null ? '' : number_format($i->tax_rate_bps / 100, 2, '.', ''),
                        'tax_exemption_reason' => $i->tax_exemption_reason, 'coupon' => $coupons[$i->coupon_id] ?? '', 'wallet_credit_applied' => self::money((int) $i->wallet_credit_applied),
                        'finalized_at' => $i->finalized_at, 'voided_at' => $i->voided_at, 'notes' => $i->notes,
                        'billing_snapshot' => $json->keep($i->billing_snapshot, self::SNAPSHOT_KEYS, 'invoices.billing_snapshot'),
                        'metadata' => $json->keep($i->metadata, [], 'invoices.metadata'), 'created_at' => $i->created_at, 'updated_at' => $i->updated_at];
                }
            },
            'subscription_details' => function () use ($id, $coupons, $json) {
                foreach (DB::table('subscriptions')->where('company_id', $id)->orderBy('id')->cursor() as $s) {
                    yield ['subscription_id' => $s->id, 'plan' => $s->plan_key, 'trial_ends_at' => $s->trial_ends_at, 'billing_anchor_day' => $s->billing_anchor_day,
                        'coupon' => $coupons[$s->coupon_id] ?? '', 'coupon_months_remaining' => $s->coupon_months_remaining, 'is_current' => $s->is_current ? 'yes' : 'no',
                        'metadata' => $json->keep($s->metadata, [], 'subscriptions.metadata'), 'updated_at' => $s->updated_at];
                }
            },
        ];
        foreach (self::FILES as $file => $columns) {
            $sink->csv("billing/$file.csv", "billing_$file", $columns, $rows[$file]());
        }
        $json->declareDropped($sink);
    }
}
